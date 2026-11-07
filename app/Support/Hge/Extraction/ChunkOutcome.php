<?php

namespace App\Support\Hge\Extraction;

/**
 * How one chunk went: rows staged and whether more pages remain, or why it stopped.
 */
final class ChunkOutcome
{
    private function __construct(
        public readonly bool $ok,
        public readonly string $message = '',
        public readonly int $rows = 0,
        public readonly bool $hasMore = false,
        public readonly int $through = 0,
        public readonly int $total = 0,
    ) {}

    public static function ok(int $rows, bool $hasMore, int $through, int $total): self
    {
        return new self(true, '', $rows, $hasMore, $through, $total);
    }

    public static function failed(string $message): self
    {
        return new self(false, $message);
    }
}
