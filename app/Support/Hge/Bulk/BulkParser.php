<?php

namespace App\Support\Hge\Bulk;

/**
 * Turns the rows of an uploaded applicant sheet into de-duplicated people, for
 * the bulk filing of HGE applications. No database: the matching against saved
 * graduates is BulkMatcher's job.
 *
 * The sheet is the source system's own export: `CoEIssueDate` (the date
 * applied), `LName`, `FName`, `MI`, `MName`, `ExtName`. The header row is found
 * within the first rows, so both the downloadable template (which has an
 * instruction block above it) and a raw export (header on row 1) work. MI and
 * MName are optional, and `_` in them means "no middle name". A row with a
 * missing name or an unreadable date is reported, never dropped silently. The
 * same person on several rows keeps the earliest date.
 */
class BulkParser
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_ROWS = 50000;

    private const HEADER_SCAN_ROWS = 10;

    private const EXT_TOKENS = ['JR', 'SR', 'II', 'III', 'IV'];

    private const HONORIFIC_TOKENS = ['MS', 'MR', 'MRS', 'MISS', 'DR', 'ENGR', 'ATTY'];

    /** Header spellings (A–Z and 0–9 only) that mean each field. */
    private const ALIASES = [
        'date' => ['COEISSUEDATE', 'DATEAPPLIED', 'APPLICATIONDATE', 'DATEOFAPPLICATION', 'COEDATE', 'DATE'],
        'last' => ['LNAME', 'LASTNAME', 'SURNAME'],
        'first' => ['FNAME', 'FIRSTNAME', 'GIVENNAME'],
        'mi' => ['MI', 'MIDDLEINITIAL'],
        'middle' => ['MNAME', 'MIDDLENAME'],
        'ext' => ['EXTNAME', 'EXTENSIONNAME', 'EXTENSION', 'SUFFIX', 'EXT'],
    ];

    /**
     * Upper case, with the accents that real Philippine names carry removed (Ñ becomes N).
     */
    public static function fold(string $value): string
    {
        return strtoupper(strtr($value, [
            'Ñ' => 'N', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Ü' => 'U', 'ü' => 'u',
        ]));
    }

    public static function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /**
     * "No value": blank, or only filler such as "_", "__.", "." or "-".
     */
    public static function isNone(string $value): bool
    {
        return preg_match('/^[\s_.\-\\\\\/]*$/u', $value) === 1;
    }

    /**
     * JR., JR → JR; III → III; anything unrecognised ("." or "\") → ''.
     */
    public static function normalizeExt(string $value): string
    {
        $value = preg_replace('/[^A-Z]/', '', self::fold($value)) ?? '';

        return in_array($value, self::EXT_TOKENS, true) ? $value : '';
    }

    /**
     * The tokens of a name with punctuation, honorifics, pure numbers (stray
     * GWA text such as "1.56") and generational suffixes taken out.
     *
     * @return array{tokens: list<string>, ext: string}
     */
    public static function nameTokens(string $name): array
    {
        $folded = preg_replace('/[^A-Z0-9 ]+/', ' ', self::fold($name)) ?? '';
        $tokens = [];
        $ext = '';

        foreach (preg_split('/\s+/', trim($folded)) as $token) {
            if ($token === '' || ctype_digit($token) || in_array($token, self::HONORIFIC_TOKENS, true)) {
                continue;
            }

            if (in_array($token, self::EXT_TOKENS, true)) {
                $ext = $token;

                continue;
            }

            $tokens[] = $token;
        }

        return ['tokens' => $tokens, 'ext' => $ext];
    }

    /**
     * A real Excel date (the raw serial number the .xls reader returns), ISO
     * "2024-04-02", US "4/2/2024" (the order the source system shows),
     * "2024/04/02", or a date with a month name. Anything else is invalid, as is
     * a date before 1990 or after next year: an application date cannot be ancient
     * or far in the future.
     */
    public static function parseDate(string $raw, bool $date1904 = false): ?string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return null;
        }

        $date = null;

        if (is_numeric($raw)) {
            $serial = (float) $raw + ($date1904 ? 1462 : 0);
            $date = $serial >= 1 && $serial <= 2958465 ? gmdate('Y-m-d', ((int) floor($serial) - 25569) * 86400) : null;
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m) || preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $raw, $m)) {
            $date = checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $raw, $m)) {
            $date = checkdate((int) $m[1], (int) $m[2], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : null;
        } elseif (preg_match('/[A-Za-z]{3}/', $raw)) {
            $time = strtotime($raw);
            $date = $time !== false ? date('Y-m-d', $time) : null;
        }

        $year = $date === null ? 0 : (int) substr($date, 0, 4);

        return $year >= 1990 && $year <= (int) date('Y') + 1 ? $date : null;
    }

    /**
     * @param  array<int, array<int, string>>  $grid  see SpreadsheetReader
     * @return array{ok: false, error: string}|array{ok: true, people: list<array<string, mixed>>, rows_read: int, duplicate_rows: int, errors: list<array{row: int, message: string, name: string}>}
     */
    public static function parse(array $grid, bool $date1904 = false): array
    {
        $rowNumbers = array_keys($grid);
        sort($rowNumbers);
        $headerRow = null;
        $columns = [];

        foreach ($rowNumbers as $rowNumber) {
            if ($rowNumber > self::HEADER_SCAN_ROWS) {
                break;
            }

            $found = [];

            foreach ($grid[$rowNumber] as $column => $value) {
                $normalized = preg_replace('/[^A-Z0-9]/', '', self::fold((string) $value)) ?? '';

                foreach (self::ALIASES as $field => $names) {
                    if (! isset($found[$field]) && in_array($normalized, $names, true)) {
                        $found[$field] = (int) $column;
                    }
                }
            }

            if (isset($found['date'], $found['last'], $found['first'])) {
                $headerRow = $rowNumber;
                $columns = $found;
                break;
            }
        }

        if ($headerRow === null) {
            return ['ok' => false, 'error' => 'The file must have a header row with the columns CoEIssueDate (date applied), LName (last name), FName (first name), MI, MName (middle name) and ExtName. Use the downloadable template.'];
        }

        $cell = fn (array $row, string $field): string => isset($columns[$field]) ? self::clean((string) ($row[$columns[$field]] ?? '')) : '';
        $people = [];
        $errors = [];
        $rowsRead = 0;
        $duplicateRows = 0;

        foreach ($rowNumbers as $rowNumber) {
            if ($rowNumber <= $headerRow) {
                continue;
            }

            $row = $grid[$rowNumber];
            [$last, $first, $rawDate, $miRaw, $middleRaw, $extRaw] = [$cell($row, 'last'), $cell($row, 'first'), $cell($row, 'date'), $cell($row, 'mi'), $cell($row, 'middle'), $cell($row, 'ext')];

            if ($last === '' && $first === '' && $rawDate === '' && $miRaw === '' && $middleRaw === '' && $extRaw === '') {
                continue;
            }

            $rowsRead++;
            $label = trim("{$last}, {$first}", ' ,');

            if ($last === '' || $first === '') {
                $errors[] = ['row' => $rowNumber, 'message' => 'Last name and first name are required.', 'name' => $label];

                continue;
            }

            $date = self::parseDate($rawDate, $date1904);

            if ($date === null) {
                $errors[] = ['row' => $rowNumber, 'message' => $rawDate === '' ? 'The date applied is missing.' : 'The date applied is not a valid date.', 'name' => $label];

                continue;
            }

            $middle = self::isNone($middleRaw) ? '' : $middleRaw;
            $initial = ! self::isNone($miRaw) && preg_match('/[A-Z]/', self::fold($miRaw), $m) ? $m[0] : '';
            $ext = self::normalizeExt($extRaw);
            $key = implode('|', [self::fold($last), self::fold($first), $initial, self::fold($middle), $ext]);

            if (isset($people[$key])) {
                $duplicateRows++;
                $people[$key]['date'] = min($people[$key]['date'], $date);

                continue;
            }

            $people[$key] = ['row' => $rowNumber, 'date' => $date, 'last' => $last, 'first' => $first, 'mi' => $initial, 'middle' => $middle, 'ext' => $ext];

            if (count($people) > self::MAX_ROWS) {
                return ['ok' => false, 'error' => 'The file has too many rows (maximum '.number_format(self::MAX_ROWS).').'];
            }
        }

        return ['ok' => true, 'people' => array_values($people), 'rows_read' => $rowsRead, 'duplicate_rows' => $duplicateRows, 'errors' => $errors];
    }
}
