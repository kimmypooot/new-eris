<?php

namespace App\Support\Csv;

/**
 * What a CSV import did: rows kept, rows refused and why (the first 100).
 */
final class ImportResult
{
    public const MAX_ERRORS = 100;

    /** @var list<string> */
    public array $errors = [];

    public int $imported = 0;

    public int $skipped = 0;

    public function reject(int $line, string $reason): void
    {
        $this->skipped++;

        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = "Row {$line}: {$reason}";
        }
    }

    public function total(): int
    {
        return $this->imported + $this->skipped;
    }

    /**
     * @return array{imported: int, skipped: int, errors: list<string>}
     */
    public function toArray(): array
    {
        return ['imported' => $this->imported, 'skipped' => $this->skipped, 'errors' => $this->errors];
    }
}
