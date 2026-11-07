<?php

namespace App\Support\Osus;

/**
 * The Duplicate Checker's work on a spreadsheet: reading it into a header
 * and a grid of rows, and finding the values that repeat in one column.
 */
class DuplicateChecker
{
    public const MODULE = 'duplicate_checker';

    /** Most data rows a file may have; the grid is kept whole in the task. */
    public const MAX_ROWS = 50000;

    /**
     * Reads an upload: the first row is the header, the rest are data.
     *
     * @return array{ok: true, headers: list<string>, data: list<list<string>>}|array{ok: false, error: string}
     */
    public static function read(string $path, string $originalName): array
    {
        return Grid::table($path, $originalName, self::MAX_ROWS);
    }

    /**
     * The values that appear on more than one row of a column, with the rows
     * that hold them. Blank cells are not duplicates of each other. Row numbers
     * count the header as row 1, as in the spreadsheet.
     *
     * @param  list<list<string>>  $data
     * @return list<array{value: string, count: int, rows: list<array{index: int, number: int, cells: list<string>}>}>
     */
    public static function groups(array $data, int $column): array
    {
        $byValue = [];

        foreach ($data as $index => $row) {
            $value = trim($row[$column] ?? '');

            if ($value !== '') {
                $byValue[$value][] = $index;
            }
        }

        $groups = [];

        foreach ($byValue as $value => $indexes) {
            if (count($indexes) > 1) {
                $groups[] = [
                    'value' => (string) $value,
                    'count' => count($indexes),
                    'rows' => array_map(fn (int $index) => ['index' => $index, 'number' => $index + 2, 'cells' => $data[$index]], $indexes),
                ];
            }
        }

        return $groups;
    }
}
