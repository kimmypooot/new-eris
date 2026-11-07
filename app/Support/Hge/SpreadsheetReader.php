<?php

namespace App\Support\Hge;

use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Reads the first sheet of a spreadsheet file as a plain grid of text,
 * `[row number => [column number => text]]` (both counted from 1, empty cells
 * left out), whatever the format. Callers parse the grid and never see the
 * format. `.xlsx` is read with OpenSpout (streaming, so a big file does not
 * fill memory); `.csv` is read here, since real CSVs come in Excel's ';' and
 * tab flavours and in Windows-1252, not just UTF-8 with commas.
 */
class SpreadsheetReader
{
    public const EXTENSIONS = ['xlsx', 'xls', 'csv'];

    /**
     * An uploaded file in any supported format. The extension AND the content
     * signature must agree, so a renamed file is refused with a clear message.
     * `date1904` says which calendar base a legacy .xls uses for its date serials.
     *
     * @return array{ok: true, rows: array<int, array<int, string>>, date1904: bool}|array{ok: false, error: string}
     */
    public static function readFile(string $path, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $signature = (string) @file_get_contents($path, false, null, 0, 8);

        if ($extension === 'xls') {
            return strncmp($signature, XlsReader::SIGNATURE, 8) === 0 ? XlsReader::read($path) : ['ok' => false, 'error' => 'The file is not a valid Excel (.xls) file.'];
        }

        if ($extension === 'xlsx') {
            $rows = strncmp($signature, 'PK', 2) === 0 ? self::readXlsx($path) : null;

            return $rows === null ? ['ok' => false, 'error' => 'The file is not a valid Excel (.xlsx) file.'] : ['ok' => true, 'rows' => $rows, 'date1904' => false];
        }

        if ($extension === 'csv') {
            $rows = self::readCsv($path);

            return $rows === null ? ['ok' => false, 'error' => 'The file could not be read.'] : ['ok' => true, 'rows' => $rows, 'date1904' => false];
        }

        return ['ok' => false, 'error' => 'Only .xls, .xlsx or .csv files are accepted.'];
    }

    /**
     * @return array<int, array<int, string>>|null null if the file cannot be read as that format
     */
    public static function read(string $path, string $extension): ?array
    {
        $result = self::readFile($path, "file.{$extension}");

        return $result['ok'] ? $result['rows'] : null;
    }

    /**
     * @return array<int, array<int, string>>|null
     */
    public static function readXlsx(string $path): ?array
    {
        $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));

        try {
            $reader->open($path);
            $grid = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $rowNumber => $row) {
                    foreach ($row->toArray() as $column => $value) {
                        $text = self::cellText($value);

                        if ($text !== '') {
                            $grid[$rowNumber][$column + 1] = $text;
                        }
                    }
                }

                break;
            }

            $reader->close();

            return $grid;
        } catch (\Throwable $e) {
            logger()->warning('A spreadsheet could not be read: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @return array<int, array<int, string>>|null
     */
    public static function readCsv(string $path): ?array
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($contents, "\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn (string $candidate) => substr_count($firstLine, $candidate))->first();

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $grid = [];
        $rowNumber = 0;

        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $rowNumber++;

            foreach ($cells as $column => $value) {
                $text = trim((string) $value);

                if ($text !== '') {
                    $grid[$rowNumber][$column + 1] = $text;
                }
            }
        }

        fclose($stream);

        return $grid;
    }

    private static function cellText(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            is_float($value) => $value == floor($value) ? (string) (int) $value : (string) $value,
            default => trim((string) $value),
        };
    }
}
