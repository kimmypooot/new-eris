<?php

namespace App\Support\Hge;

use App\Enums\GraduateSource;
use App\Enums\LatinHonor;

/**
 * The rows of a review, between the browser and the database. Nothing from the
 * browser is trusted as it arrives: `clean()` keeps only the known fields in
 * their proper types, and `errors()` is what makes a row fit to be saved.
 *
 * A row is `graduate_name`, `course`, `latin_honor`, `graduation_date` (Y-m-d
 * or null), `graduation_year`, `source`, and, when it is a saved record being
 * reviewed, its `id`. A `locked` row is a saved record with a filed
 * application, carried through a re-extraction untouched (`applied_on` says when).
 */
class StagedRows
{
    public const LOCKED_MESSAGE = 'A record with a filed application cannot be changed or removed here.';

    public const MAX_ROWS = 5000;

    /**
     * @param  array<int, mixed>  $rows  as sent by the browser
     * @return list<array<string, mixed>>
     */
    public static function clean(array $rows): array
    {
        $clean = [];

        foreach (array_slice(array_values($rows), 0, self::MAX_ROWS) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $date = self::date($row['graduation_date'] ?? null);

            $cleaned = [
                'graduate_name' => trim((string) ($row['graduate_name'] ?? '')),
                'course' => trim((string) ($row['course'] ?? '')),
                'latin_honor' => (string) ($row['latin_honor'] ?? ''),
                'graduation_date' => $date,
                // The year always follows the date when there is one.
                'graduation_year' => $date !== null ? (int) substr($date, 0, 4) : (int) ($row['graduation_year'] ?? 0),
                'source' => GraduateSource::tryFrom((string) ($row['source'] ?? ''))?->value,
            ];

            if (isset($row['id']) && (int) $row['id'] > 0) {
                $cleaned['id'] = (int) $row['id'];
            }

            if (! empty($row['locked'])) {
                $cleaned['locked'] = true;
                $cleaned['applied_on'] = self::date($row['applied_on'] ?? null);
            }

            $clean[] = $cleaned;
        }

        return $clean;
    }

    /**
     * What is wrong with a row, in words the person fixing it can use. Empty if it can be saved.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public static function errors(array $row): array
    {
        $errors = [];
        $name = trim((string) ($row['graduate_name'] ?? ''));

        if ($name === '') {
            $errors[] = 'The graduate name is required.';
        } elseif (mb_strlen($name) > 255) {
            $errors[] = 'The graduate name is too long.';
        }

        if (mb_strlen((string) ($row['course'] ?? '')) > 255) {
            $errors[] = 'The course is too long.';
        }

        if (LatinHonor::tryFrom((string) ($row['latin_honor'] ?? '')) === null) {
            $errors[] = 'Latin Honor must be one of the three recognised values.';
        }

        $year = (int) ($row['graduation_year'] ?? 0);

        if ($year < 1901 || $year > 2155) {
            $errors[] = 'Year graduated must be a valid 4-digit year.';
        }

        return $errors;
    }

    /**
     * A Y-m-d date that really exists, or null.
     */
    public static function date(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * The 1-based numbers of the rows that cannot be saved yet (locked rows are kept as saved, never checked).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    public static function incomplete(array $rows): array
    {
        $numbers = [];

        foreach ($rows as $index => $row) {
            if (empty($row['locked']) && self::errors($row) !== []) {
                $numbers[] = $index + 1;
            }
        }

        return $numbers;
    }
}
