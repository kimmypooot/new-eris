<?php

namespace App\Support\Osus;

use RuntimeException;

/**
 * Joins the rows of several spreadsheets that share the first file's header.
 */
class ExcelMerger
{
    public const MODULE = 'excel_merger';

    public const MAX_FILES = 20;

    public const MAX_ROWS = 100000;

    /**
     * The first file sets the header. Another file is joined only if its
     * header matches (ignoring case and surrounding spaces), and its rows are
     * padded or cut to that width; otherwise it is skipped with a note.
     *
     * @param  list<array{name: string, path: string}>  $files
     * @return array{headers: list<string>, data: list<list<string>>, stats: list<array{name: string, rows: int, ok: bool, note: string}>}
     *
     * @throws RuntimeException when nothing can be merged
     */
    public static function merge(array $files): array
    {
        $headers = null;
        $data = [];
        $stats = [];

        foreach ($files as $file) {
            $read = Grid::read($file['path'], $file['name']);

            if (! $read['ok']) {
                throw new RuntimeException('"'.$file['name'].'": '.$read['error']);
            }

            $rows = $read['rows'];

            if ($rows === []) {
                if ($headers === null) {
                    throw new RuntimeException('"'.$file['name'].'" is empty, so it cannot set the header.');
                }

                $stats[] = ['name' => $file['name'], 'rows' => 0, 'ok' => false, 'note' => 'Empty file, skipped.'];

                continue;
            }

            $header = array_shift($rows);

            if ($headers === null) {
                $headers = $header;
            } elseif (! self::headersMatch($headers, $header)) {
                $stats[] = ['name' => $file['name'], 'rows' => 0, 'ok' => false, 'note' => 'Header does not match the first file, skipped.'];

                continue;
            }

            foreach ($rows as $row) {
                $data[] = array_slice(array_pad($row, count($headers), ''), 0, count($headers));
            }

            if (count($data) > self::MAX_ROWS) {
                throw new RuntimeException('The merge would have more than '.number_format(self::MAX_ROWS).' rows.');
            }

            $stats[] = ['name' => $file['name'], 'rows' => count($rows), 'ok' => true, 'note' => ''];
        }

        if ($data === []) {
            throw new RuntimeException('There are no data rows to merge. Every file may have been skipped.');
        }

        return ['headers' => $headers, 'data' => $data, 'stats' => $stats];
    }

    /**
     * @param  list<string>  $base
     * @param  list<string>  $candidate
     */
    private static function headersMatch(array $base, array $candidate): bool
    {
        $normalise = fn (array $header) => array_map(fn (string $name) => mb_strtolower(trim($name)), $header);

        return $normalise($base) === $normalise($candidate);
    }
}
