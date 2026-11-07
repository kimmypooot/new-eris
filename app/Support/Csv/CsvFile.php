<?php

namespace App\Support\Csv;

use Closure;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Reads an uploaded CSV the way the legacy imports did: a UTF-8 byte order
 * mark is dropped, and a cell that is not valid UTF-8 is taken as Windows-1252,
 * which is what Excel on a Filipino-locale Windows saves (so ñ and Ñ survive).
 */
class CsvFile
{
    /**
     * Calls `$row` with each non-empty row and its 1-based line number.
     *
     * @param  Closure(list<string>, int): void  $row
     */
    public static function eachRow(UploadedFile $file, Closure $row): void
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            throw new RuntimeException('The uploaded file could not be opened.');
        }

        try {
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $line = 0;

            while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $line++;

                if (implode('', $cells) === '') {
                    continue;
                }

                $row(array_map(fn (?string $cell) => self::utf8(trim((string) $cell)), $cells), $line);
            }
        } finally {
            fclose($handle);
        }
    }

    public static function utf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
