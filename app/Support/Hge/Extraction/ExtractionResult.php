<?php

namespace App\Support\Hge\Extraction;

/**
 * What one extractor made of one file (or page slice): rows, or a failure
 * that says why, so the caller can tell a quota problem from a slow answer
 * from an unreachable service.
 */
final class ExtractionResult
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function __construct(
        public readonly bool $ok,
        public readonly array $rows = [],
        public readonly bool $unreachable = false,
        public readonly bool $timedOut = false,
        public readonly bool $quota = false,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public static function ok(array $rows): self
    {
        return new self(true, $rows);
    }

    public static function failed(bool $unreachable = false, bool $timedOut = false, bool $quota = false): self
    {
        return new self(false, [], $unreachable, $timedOut, $quota);
    }
}
