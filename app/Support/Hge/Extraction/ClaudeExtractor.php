<?php

namespace App\Support\Hge\Extraction;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads the document with Claude through the Messages API: the PDF or image
 * goes in as a document/image block with the same prompt as Gemini's, and the
 * answer is forced into a JSON schema. A refusal or a cut-off answer yields no
 * rows. A page Claude read and found no graduates on (a signature page) is a
 * real, empty answer, not a failure.
 */
class ClaudeExtractor extends AiExtractor
{
    private const DEFAULT_URL = 'https://api.anthropic.com/v1/messages';

    private const API_VERSION = '2023-06-01';

    private const MAX_TOKENS = 16000;

    public function __construct(array $keys, protected ?string $model = null, ?string $baseUrl = null)
    {
        parent::__construct($keys, $baseUrl ?? self::DEFAULT_URL);
        $this->model ??= config('hge.ai.claude_model') ?: 'claude-sonnet-5-5';
    }

    /**
     * The answer shape the model is held to.
     *
     * @return array<string, mixed>
     */
    public static function responseSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'rows' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'graduate_name' => ['type' => 'string'],
                            'course' => ['type' => 'string'],
                            'latin_honor' => ['type' => 'string', 'enum' => ['CUM LAUDE', 'MAGNA CUM LAUDE', 'SUMMA CUM LAUDE']],
                            'graduation_date' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                        ],
                        'required' => ['graduate_name', 'course', 'latin_honor', 'graduation_date'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['rows'],
            'additionalProperties' => false,
        ];
    }

    protected function payload(string $base64, string $mimeType): array
    {
        $kind = $mimeType === 'application/pdf' ? 'document' : 'image';
        $prompt = str_replace('Return ONLY the JSON array, no other text.', 'Return the JSON array as the "rows" property of a JSON object, no other text.', HonorRows::prompt());

        return [
            'model' => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::responseSchema()]],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => $kind, 'source' => ['type' => 'base64', 'media_type' => $mimeType, 'data' => $base64]],
                    ['type' => 'text', 'text' => $prompt],
                ],
            ]],
        ];
    }

    protected function send(array $payload, string $key, int $timeout): Response
    {
        return Http::timeout($timeout)->connectTimeout(20)->asJson()->acceptJson()
            ->withHeaders(['x-api-key' => $key, 'anthropic-version' => self::API_VERSION])
            ->post($this->baseUrl, $payload);
    }

    protected function resultFrom(array $decoded): ExtractionResult
    {
        if (in_array($decoded['stop_reason'] ?? null, ['refusal', 'max_tokens'], true)) {
            return ExtractionResult::failed();
        }

        $text = collect($decoded['content'] ?? [])->first(fn ($block) => is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null))['text'] ?? null;
        $parsed = is_string($text) ? json_decode($text, true) : null;
        $rows = is_array($parsed) ? ($parsed['rows'] ?? null) : null;

        if (! is_array($rows) || ! array_is_list($rows)) {
            return ExtractionResult::failed();
        }

        // A clean "end_turn" with an empty list is Claude saying there is nothing on this page.
        if ($rows === []) {
            return ($decoded['stop_reason'] ?? null) === 'end_turn' ? ExtractionResult::ok([]) : ExtractionResult::failed();
        }

        $normalized = HonorRows::normalize($rows);

        return $normalized === [] ? ExtractionResult::failed() : ExtractionResult::ok($normalized);
    }

    protected static function rotateStatuses(): array
    {
        return [429, 402, 401, 403];
    }

    protected static function quotaStatuses(): array
    {
        return [429, 402];
    }
}
