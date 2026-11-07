<?php

namespace App\Support\Osus;

use App\Support\Hge\SpreadsheetReader;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A spreadsheet as a plain grid for the OSUS tools: read an upload into
 * trimmed rows of equal width, and write a header and rows back out.
 */
class Grid
{
    /**
     * The rows of the first sheet, blank rows dropped, every row padded to
     * the widest. The first row is usually the header.
     *
     * @return array{ok: true, rows: list<list<string>>}|array{ok: false, error: string}
     */
    public static function read(string $path, string $originalName): array
    {
        $result = SpreadsheetReader::readFile($path, $originalName);

        if (! $result['ok']) {
            return $result;
        }

        $grid = $result['rows'];
        ksort($grid);
        $width = $grid === [] ? 0 : max(array_map(fn (array $row) => $row === [] ? 0 : max(array_keys($row)), $grid));
        $rows = [];

        foreach ($grid as $cells) {
            $row = [];

            for ($column = 1; $column <= $width; $column++) {
                $row[] = trim($cells[$column] ?? '');
            }

            if (array_filter($row, fn (string $cell) => $cell !== '') !== []) {
                $rows[] = $row;
            }
        }

        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * An upload as a header and data rows; the first row is the header.
     *
     * @return array{ok: true, headers: list<string>, data: list<list<string>>}|array{ok: false, error: string}
     */
    public static function table(string $path, string $originalName, int $maxRows): array
    {
        $result = self::read($path, $originalName);

        if (! $result['ok']) {
            return $result;
        }

        $rows = $result['rows'];

        if (count($rows) < 2) {
            return ['ok' => false, 'error' => 'The file must have a header row and at least one data row.'];
        }

        if (count($rows) - 1 > $maxRows) {
            return ['ok' => false, 'error' => 'The file has more than '.number_format($maxRows).' rows. Split it and work on the parts.'];
        }

        return ['ok' => true, 'headers' => array_shift($rows), 'data' => $rows];
    }

    /**
     * Applies cell edits to the data rows. Nothing changes unless every edit
     * lies inside the grid.
     *
     * @param  list<list<string>>  $data
     * @param  list<array{row: int, column: int, value: string|null}>  $cells
     */
    public static function applyEdits(array &$data, int $width, array $cells): bool
    {
        foreach ($cells as $cell) {
            if (! isset($data[$cell['row']]) || $cell['column'] >= $width) {
                return false;
            }
        }

        foreach ($cells as $cell) {
            $data[$cell['row']][$cell['column']] = trim((string) ($cell['value'] ?? ''));
        }

        return true;
    }
    /**
     * Writes the headers and rows to a temporary workbook; the caller sends
     * and deletes it. Data rows whose place is in `$highlight` are shaded.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $data
     * @param  list<int>  $highlight
     */
    public static function workbook(array $headers, array $data, array $highlight = []): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osus_'.bin2hex(random_bytes(6)).'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValuesWithStyle($headers, (new Style)->withFontBold(true)));

        $shade = (new Style)->withBackgroundColor('FFF3CD');
        $marked = array_flip($highlight);

        foreach ($data as $index => $row) {
            $writer->addRow(isset($marked[$index]) ? Row::fromValuesWithStyle($row, $shade) : Row::fromValues($row));
        }

        $writer->close();

        return $path;
    }
}
