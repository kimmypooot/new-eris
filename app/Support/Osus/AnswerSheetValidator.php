<?php

namespace App\Support\Osus;

/**
 * The Answer Sheet Validator's checks: the digits of ADF and EDQ together must
 * number the exam's items, and AnsNo must have the expected number of digits.
 */
class AnswerSheetValidator
{
    public const MODULE = 'answer_sheet_validator';

    public const MAX_ROWS = 50000;

    /**
     * The places of the three columns (matched by header, ignoring case), or
     * null for a column the header lacks.
     *
     * @param  list<string>  $headers
     * @return array{adf: int|null, edq: int|null, ansno: int|null}
     */
    public static function columns(array $headers, string $adf, string $edq, string $ansno): array
    {
        $wanted = ['adf' => mb_strtolower(trim($adf)), 'edq' => mb_strtolower(trim($edq)), 'ansno' => mb_strtolower(trim($ansno))];
        $found = ['adf' => null, 'edq' => null, 'ansno' => null];

        foreach ($headers as $index => $header) {
            foreach ($wanted as $key => $name) {
                if ($found[$key] === null && mb_strtolower(trim($header)) === $name) {
                    $found[$key] = $index;
                }
            }
        }

        return $found;
    }

    /**
     * Checks every row. A limit of 0 turns that check off. The edited AnsNo
     * (`$edits`, by row place) is what is counted; the original is kept to show.
     * Row numbers count the header as row 1.
     *
     * @param  list<list<string>>  $data
     * @param  array{adf: int, edq: int, ansno: int}  $columns
     * @param  array<int, string>  $edits
     * @return array{
     *     adf_failures: list<array{index: int, number: int, adf: string, edq: string, digits: int}>,
     *     ansno_rows: list<array{index: int, number: int, original: string, value: string, edited: bool, digits: int, pass: bool}>,
     *     summary: array{rows: int, adf_pass: int, adf_fail: int, ansno_pass: int, ansno_fail: int, edited: int}
     * }
     */
    public static function validate(array $data, array $columns, int $totalItems, int $ansnoDigits, array $edits): array
    {
        $adfFailures = [];
        $ansnoRows = [];
        $ansnoFail = 0;
        $edited = 0;

        foreach ($data as $index => $row) {
            $adf = trim($row[$columns['adf']] ?? '');
            $edq = trim($row[$columns['edq']] ?? '');
            $digits = self::digits($adf.$edq);

            if ($totalItems > 0 && $digits !== $totalItems) {
                $adfFailures[] = ['index' => $index, 'number' => $index + 2, 'adf' => $adf, 'edq' => $edq, 'digits' => $digits];
            }

            $original = trim($row[$columns['ansno']] ?? '');
            $value = $edits[$index] ?? $original;
            $pass = $ansnoDigits <= 0 || self::digits($value) === $ansnoDigits;
            $isEdited = $value !== $original;
            $ansnoFail += $pass ? 0 : 1;
            $edited += $isEdited ? 1 : 0;

            if (! $pass || $isEdited) {
                $ansnoRows[] = ['index' => $index, 'number' => $index + 2, 'original' => $original, 'value' => $value, 'edited' => $isEdited, 'digits' => self::digits($value), 'pass' => $pass];
            }
        }

        return [
            'adf_failures' => $adfFailures,
            'ansno_rows' => $ansnoRows,
            'summary' => [
                'rows' => count($data),
                'adf_pass' => count($data) - count($adfFailures),
                'adf_fail' => count($adfFailures),
                'ansno_pass' => count($data) - $ansnoFail,
                'ansno_fail' => $ansnoFail,
                'edited' => $edited,
            ],
        ];
    }

    /**
     * Records new AnsNo values against the originals. A value equal to the
     * original takes the edit back; a blank value is ignored.
     *
     * @param  list<list<string>>  $data
     * @param  array<int, string>  $edits  the edits so far, by row place
     * @param  list<array{row: int, value: string|null}>  $changes
     * @return array<int, string>|null null if a change is outside the file
     */
    public static function applyEdits(array $data, int $ansnoColumn, array $edits, array $changes): ?array
    {
        foreach ($changes as $change) {
            if (! isset($data[$change['row']])) {
                return null;
            }
        }

        foreach ($changes as $change) {
            $value = trim((string) ($change['value'] ?? ''));
            $original = trim($data[$change['row']][$ansnoColumn] ?? '');

            if ($value === $original) {
                unset($edits[$change['row']]);
            } elseif ($value !== '') {
                $edits[$change['row']] = $value;
            }
        }

        return $edits;
    }

    /**
     * The rows as a download: either the original file with the edited AnsNo
     * added as a last column (audit), or the file with AnsNo replaced
     * (processed). Returns the headers, the rows and the places of the edited rows.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $data
     * @param  array<int, string>  $edits
     * @return array{headers: list<string>, data: list<list<string>>, edited: list<int>}
     */
    public static function export(array $headers, array $data, int $ansnoColumn, array $edits, bool $audit): array
    {
        $rows = [];
        $edited = [];

        foreach ($data as $index => $row) {
            $original = trim($row[$ansnoColumn] ?? '');
            $value = $edits[$index] ?? $original;

            if ($value !== $original) {
                $edited[] = $index;
            }

            if ($audit) {
                $row[] = $value;
            } else {
                $row[$ansnoColumn] = $value;
            }

            $rows[] = $row;
        }

        return ['headers' => $audit ? [...$headers, 'AnsNo_Edited'] : $headers, 'data' => $rows, 'edited' => $edited];
    }

    private static function digits(string $value): int
    {
        return strlen(preg_replace('/\D/', '', $value));
    }
}
