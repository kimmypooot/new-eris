<?php

namespace App\Support\Hge\Extraction;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Reads a document with an AI provider and returns staged rows. The keys are
 * tried in order: a rejected or out-of-quota key moves straight to the next
 * (no point waiting); an overload or a dropped connection gets short retries
 * on the same key first; a slow answer is not repeated on the same key (it
 * would only wait as long again). All failures come back as a result that says
 * which kind it was, so the caller can pick the message and decide whether
 * another provider is worth trying.
 */
abstract class AiExtractor
{
    /** Longest a single request may take; a dense 2-page chunk was measured at ~90s. */
    public const REQUEST_TIMEOUT_SECONDS = 180;

    /** A new request is not started with less than this left of the time budget. */
    public const MIN_ATTEMPT_SECONDS = 30;

    private const ATTEMPTS_PER_KEY = 3;

    private ?float $deadline = null;

    /**
     * @param  list<string>  $keys  empty values are dropped
     */
    public function __construct(protected array $keys, protected ?string $baseUrl = null)
    {
        $this->keys = array_values(array_filter($keys, fn ($key) => $key !== '' && $key !== null));
    }

    /**
     * No request is started, or allowed to run, past this unix time.
     */
    public function setDeadline(float $unixTime): void
    {
        $this->deadline = $unixTime;
    }

    /**
     * How many seconds the next request may run: the normal limit cut to what
     * is left of the budget, or null when too little is left to be worth starting.
     */
    public static function timeoutFor(?float $deadline, float $now): ?int
    {
        if ($deadline === null) {
            return self::REQUEST_TIMEOUT_SECONDS;
        }

        $remaining = (int) floor($deadline - $now);

        return $remaining < self::MIN_ATTEMPT_SECONDS ? null : min(self::REQUEST_TIMEOUT_SECONDS, $remaining);
    }

    public function extract(string $path): ExtractionResult
    {
        if ($this->keys === []) {
            return ExtractionResult::failed();
        }

        $bytes = @file_get_contents($path);

        if ($bytes === false) {
            return ExtractionResult::failed();
        }

        try {
            $decoded = $this->callWithRotation($this->payload(base64_encode($bytes), self::mimeTypeFor($path)));
        } catch (AiRequestFailed $e) {
            logger()->warning(static::class.': '.$e->getMessage());
            $this->onFailure($e);

            return ExtractionResult::failed(
                unreachable: $e->httpCode === null && ! $e->timedOut,
                timedOut: $e->timedOut,
                quota: $e->httpCode !== null && in_array($e->httpCode, static::quotaStatuses(), true),
            );
        }

        $this->onSuccess();

        return $this->resultFrom($decoded);
    }

    /**
     * The MIME type the provider is told the file is, from its extension.
     * Anything that is not a JPEG or PNG image is sent as a PDF.
     */
    public static function mimeTypeFor(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/pdf',
        };
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function payload(string $base64, string $mimeType): array;

    abstract protected function send(array $payload, string $key, int $timeout): Response;

    /**
     * What the decoded answer means: rows, an honest "nothing on this page",
     * or a failure.
     *
     * @param  array<string, mixed>  $decoded
     */
    abstract protected function resultFrom(array $decoded): ExtractionResult;

    /**
     * HTTP statuses that mean this key cannot be used right now, so the next key is tried at once.
     *
     * @return list<int>
     */
    abstract protected static function rotateStatuses(): array;

    /**
     * HTTP statuses that mean out of quota or credit.
     *
     * @return list<int>
     */
    abstract protected static function quotaStatuses(): array;

    /** Called after a response of any status came back (the call counted). */
    protected function onResponse(int $status): void {}

    protected function onSuccess(): void {}

    protected function onFailure(AiRequestFailed $failure): void {}

    /**
     * @return array<string, mixed>
     *
     * @throws AiRequestFailed
     */
    private function callWithRotation(array $payload): array
    {
        $last = null;

        foreach ($this->keys as $key) {
            for ($attempt = 1; $attempt <= self::ATTEMPTS_PER_KEY; $attempt++) {
                $timeout = self::timeoutFor($this->deadline, microtime(true));

                if ($timeout === null) {
                    throw $last?->timedOut ? $last : new AiRequestFailed('the time budget for the AI request is used up', null, true);
                }

                try {
                    return $this->requestOnce($payload, $key, $timeout);
                } catch (AiRequestFailed $e) {
                    $last = $e;

                    // A bad request or a malformed answer is the same for every key.
                    if (! $e->retryable) {
                        throw $e;
                    }

                    if ($e->timedOut || in_array($e->httpCode, static::rotateStatuses(), true)) {
                        continue 2;
                    }

                    if ($attempt < self::ATTEMPTS_PER_KEY) {
                        usleep(500_000 * $attempt);
                    }
                }
            }
        }

        throw $last;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AiRequestFailed on an overload, a rotated status, a timeout or a dropped connection
     * @throws AiRequestFailed (non-retryable) on any other bad answer
     */
    private function requestOnce(array $payload, string $key, int $timeout): array
    {
        try {
            $response = $this->send($payload, $key, $timeout);
        } catch (ConnectionException $e) {
            // curl 28 after connecting is a slow answer; before connecting, or any other error, never got through.
            throw new AiRequestFailed($e->getMessage(), null, str_contains($e->getMessage(), 'Operation timed out'));
        }

        $this->onResponse($response->status());

        if ($response->status() === 503 || in_array($response->status(), static::rotateStatuses(), true)) {
            throw new AiRequestFailed("HTTP {$response->status()}: ".substr($response->body(), 0, 300), $response->status());
        }

        if (! $response->successful()) {
            throw new AiRequestFailed("HTTP {$response->status()}: ".substr($response->body(), 0, 300), $response->status(), retryable: false);
        }

        $decoded = $response->json();

        if (! is_array($decoded)) {
            throw new AiRequestFailed('the answer was not valid JSON', $response->status(), retryable: false);
        }

        return $decoded;
    }
}
