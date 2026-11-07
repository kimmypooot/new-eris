<?php

namespace App\Support\Hge\Extraction;

/**
 * What every AI provider is asked, and how its answer becomes staged rows.
 */
final class HonorRows
{
    /**
     * The instruction sent with the document. The list may be a scan, a photo,
     * a table or a narrative letter; signatories are not graduates.
     */
    public static function prompt(): string
    {
        return <<<'PROMPT'
You are extracting a Latin Honor graduate list from a scanned PDF or a photo/scan image of the list for a
Philippine government eligibility database. Read the document and return a
JSON array. Each element must have exactly these fields:
- graduate_name: the full name of the honor graduate, exactly as printed (do not reorder or reformat)
- course: the degree/course exactly as printed
- latin_honor: one of "CUM LAUDE", "MAGNA CUM LAUDE", "SUMMA CUM LAUDE"
- graduation_date: the date of graduation in YYYY-MM-DD format

Rules:
- Only include actual honor graduates listed in the table/list.
- Do NOT include signatories, registrars, deans, campus directors, or anyone in an "Approved by" / signature block — they are not graduates.
- If the document is a narrative letter (not a table) listing names under section headers (e.g. MALE/FEMALE), still extract every individual named as a graduate, using the honor/course/date stated in the surrounding text for all of them.
- Return ONLY the JSON array, no other text.
PROMPT;
    }

    /**
     * The model's decoded JSON array as staged rows. A row is dropped only when
     * it has no graduate name; every other missing or odd field passes through,
     * so review flags it for a person instead of a real graduate vanishing.
     *
     * @param  array<int, mixed>  $items
     * @return list<array{graduate_name: string, course: string, latin_honor: string, graduation_date: ?string, source: string}>
     */
    public static function normalize(array $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['graduate_name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $date = $item['graduation_date'] ?? null;

            $rows[] = [
                'graduate_name' => $name,
                'course' => trim((string) ($item['course'] ?? '')),
                'latin_honor' => mb_strtoupper(trim((string) ($item['latin_honor'] ?? ''))),
                'graduation_date' => is_string($date) && $date !== '' ? $date : null,
                'source' => 'ai',
            ];
        }

        return $rows;
    }

    /**
     * The year a school year string ends in ("2024-2025" gives 2025), used when
     * a row has no graduation date.
     */
    public static function fallbackYear(string $schoolYear): ?int
    {
        return preg_match_all('/\d{4}/', $schoolYear, $matches) ? (int) end($matches[0]) : null;
    }

    /**
     * Adds each row's graduation year: the date's year, else the fallback.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function withYears(array $rows, ?int $fallbackYear): array
    {
        return array_map(function (array $row) use ($fallbackYear) {
            $row['graduation_year'] = $row['graduation_date'] !== null ? (int) substr($row['graduation_date'], 0, 4) : $fallbackYear;

            return $row;
        }, $rows);
    }
}
