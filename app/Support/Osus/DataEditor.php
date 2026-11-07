<?php

namespace App\Support\Osus;

/**
 * The Data Editor's work on a task: finding rows, and moving rows into and
 * out of the deleted list, where they wait to be restored or downloaded.
 */
class DataEditor
{
    public const MODULE = 'data_editor';

    public const MAX_ROWS = 50000;

    /**
     * The rows with a cell containing the text (ignoring case), keeping each
     * row's place in the file. All rows when the text is empty.
     *
     * @param  list<list<string>>  $data
     * @return array<int, list<string>> row index => row
     */
    public static function find(array $data, string $text): array
    {
        $text = mb_strtolower(trim($text));

        if ($text === '') {
            return $data;
        }

        return array_filter($data, fn (array $row) => str_contains(mb_strtolower(implode("\t", $row)), $text));
    }

    /**
     * Moves the rows at the given places out of the data and onto the deleted
     * list. Returns null if a place is not a row.
     *
     * @param  list<list<string>>  $data
     * @param  list<array{row: list<string>, deleted_at: string}>  $deleted
     * @param  list<int>  $places
     * @return array{data: list<list<string>>, deleted: list<array{row: list<string>, deleted_at: string}>}|null
     */
    public static function remove(array $data, array $deleted, array $places, string $when): ?array
    {
        $places = array_unique($places);

        foreach ($places as $place) {
            if (! isset($data[$place])) {
                return null;
            }
        }

        $kept = [];

        foreach ($data as $index => $row) {
            if (in_array($index, $places, true)) {
                $deleted[] = ['row' => $row, 'deleted_at' => $when];
            } else {
                $kept[] = $row;
            }
        }

        return ['data' => $kept, 'deleted' => $deleted];
    }

    /**
     * Puts the deleted rows at the given places back at the end of the data.
     * Returns null if a place is not a deleted row.
     *
     * @param  list<list<string>>  $data
     * @param  list<array{row: list<string>, deleted_at: string}>  $deleted
     * @param  list<int>  $places
     * @return array{data: list<list<string>>, deleted: list<array{row: list<string>, deleted_at: string}>}|null
     */
    public static function restore(array $data, array $deleted, array $places): ?array
    {
        $places = array_unique($places);

        foreach ($places as $place) {
            if (! isset($deleted[$place])) {
                return null;
            }
        }

        $remaining = [];

        foreach ($deleted as $index => $entry) {
            if (in_array($index, $places, true)) {
                $data[] = $entry['row'];
            } else {
                $remaining[] = $entry;
            }
        }

        return ['data' => $data, 'deleted' => $remaining];
    }
}
