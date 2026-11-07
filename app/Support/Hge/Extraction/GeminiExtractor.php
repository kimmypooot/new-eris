<?php

namespace App\Support\Hge\Extraction;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The primary extraction path: the document goes to Gemini as it is, and the
 * model reads it and returns the rows as JSON. Unlike a text or OCR reader it
 * understands layout (wrapped cells, borderless columns, narrative letters)
 * without a handler per layout.
 */
class GeminiExtractor extends AiExtractor
{
    private const DEFAULT_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function __construct(array $keys, protected ?string $model = null, ?string $baseUrl = null)
    {
        parent::__construct($keys, $baseUrl ?? self::DEFAULT_BASE_URL);
        $this->model ??= config('hge.ai.gemini_model') ?: 'gemini-flash-latest';
    }

    protected function payload(string $base64, string $mimeType): array
    {
        return [
            'contents' => [[
                'parts' => [
                    ['text' => HonorRows::prompt()],
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64]],
                ],
            ]],
            'generationConfig' => ['responseMimeType' => 'application/json'],
        ];
    }

    protected function send(array $payload, string $key, int $timeout): Response
    {
        return Http::timeout($timeout)->connectTimeout(20)->asJson()->acceptJson()
            ->withHeaders(['x-goog-api-key' => $key])
            ->post($this->baseUrl.rawurlencode($this->model).':generateContent', $payload);
    }

    protected function resultFrom(array $decoded): ExtractionResult
    {
        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
        $items = is_string($text) ? json_decode($text, true) : null;

        if (! is_array($items) || ! array_is_list($items)) {
            return ExtractionResult::failed();
        }

        $rows = HonorRows::normalize($items);

        return $rows === [] ? ExtractionResult::failed() : ExtractionResult::ok($rows);
    }

    protected static function rotateStatuses(): array
    {
        return [429];
    }

    protected static function quotaStatuses(): array
    {
        return [429];
    }

    protected function onResponse(int $status): void
    {
        // Any response, even a 429 or 503, used up a request against the day's cap.
        AiUsage::recordGeminiCall();
    }

    protected function onSuccess(): void
    {
        AiUsage::clearQuotaExhausted();
    }

    protected function onFailure(AiRequestFailed $failure): void
    {
        // Only a 429 on the last key tried means every key is out of quota.
        if ($failure->httpCode === 429) {
            AiUsage::markQuotaExhausted();
        }
    }
}
