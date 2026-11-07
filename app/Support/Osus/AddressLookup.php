<?php

namespace App\Support\Osus;

use RuntimeException;

/**
 * Adds an Address column to a subset file by finding each person's name in a
 * master file.
 */
class AddressLookup
{
    public const MODULE = 'address_lookup';

    public const MAX_ROWS = 100000;

    private const NAME_HEADERS = ['name', 'full name', 'fullname', 'employee name', 'lname', 'last name'];

    private const ADDRESS_HEADERS = ['address', 'addr', 'home address', 'residence', 'street address'];

    /**
     * Matches every subset row to the master by name (ignoring case and extra
     * spaces; the first master row with a name wins). A name with no match,
     * or whose master address is blank, gets a blank address.
     *
     * Each column is given by header name or 1-based number; left blank, it is
     * found among the usual header names.
     *
     * @param  array{path: string, name: string}  $master
     * @param  array{path: string, name: string}  $subset
     * @param  array{master_name: string, master_address: string, subset_name: string}  $columns
     * @return array{headers: list<string>, data: list<list<string>>, matched: int, unmatched: int}
     *
     * @throws RuntimeException
     */
    public static function run(array $master, array $subset, array $columns): array
    {
        $masterRows = self::table($master, 'Master Data');
        $subsetRows = self::table($subset, 'Subset file');

        $masterHeaders = array_shift($masterRows);
        $subsetHeaders = array_shift($subsetRows);

        $nameColumn = self::column($masterHeaders, $columns['master_name'], self::NAME_HEADERS, 'the Name column in Master Data');
        $addressColumn = self::column($masterHeaders, $columns['master_address'], self::ADDRESS_HEADERS, 'the Address column in Master Data');
        $subsetColumn = self::column($subsetHeaders, $columns['subset_name'], self::NAME_HEADERS, 'the Name column in the Subset file');

        $lookup = [];

        foreach ($masterRows as $row) {
            $name = self::normalise($row[$nameColumn] ?? '');

            if ($name !== '' && ! isset($lookup[$name])) {
                $lookup[$name] = trim($row[$addressColumn] ?? '');
            }
        }

        $data = [];
        $matched = 0;

        foreach ($subsetRows as $row) {
            $address = $lookup[self::normalise($row[$subsetColumn] ?? '')] ?? '';
            $matched += $address !== '' ? 1 : 0;
            $data[] = [...$row, $address];
        }

        return ['headers' => [...$subsetHeaders, 'Address'], 'data' => $data, 'matched' => $matched, 'unmatched' => count($data) - $matched];
    }

    /**
     * @param  array{path: string, name: string}  $file
     * @return list<list<string>> the header row, then the data rows
     */
    private static function table(array $file, string $label): array
    {
        $read = Grid::read($file['path'], $file['name']);

        if (! $read['ok']) {
            throw new RuntimeException("{$label}: {$read['error']}");
        }

        if (count($read['rows']) < 2) {
            throw new RuntimeException("{$label} needs a header row and at least one data row.");
        }

        if (count($read['rows']) > self::MAX_ROWS + 1) {
            throw new RuntimeException("{$label} has more than ".number_format(self::MAX_ROWS).' rows.');
        }

        return $read['rows'];
    }

    /**
     * The place of a column: the one named or numbered by `$input`, else the
     * first header among `$usual`.
     *
     * @param  list<string>  $headers
     * @param  list<string>  $usual
     *
     * @throws RuntimeException
     */
    private static function column(array $headers, string $input, array $usual, string $what): int
    {
        $input = trim($input);

        foreach ($headers as $index => $header) {
            $name = mb_strtolower(trim($header));

            if ($name === '') {
                continue;
            }

            if ($input !== '' ? ($name === mb_strtolower($input) || (ctype_digit($input) && (int) $input - 1 === $index)) : in_array($name, $usual, true)) {
                return $index;
            }
        }

        if ($input !== '' && ctype_digit($input) && (int) $input >= 1 && (int) $input <= count($headers)) {
            return (int) $input - 1;
        }

        throw new RuntimeException("Could not find {$what}. Give its header name or column number.");
    }

    private static function normalise(string $name): string
    {
        return preg_replace('/\s+/', ' ', mb_strtoupper(trim($name)));
    }
}
