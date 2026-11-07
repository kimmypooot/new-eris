<?php

namespace App\Support\Hge;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options as WriterOptions;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The Latin Honor Excel template: build it for a school, read an uploaded
 * one, and turn its rows into staged graduate rows. The workbook is read as a
 * plain grid `[row number => [column number => text]]` (both from 1) and
 * `parse()` works on that grid alone, so the template rules are testable
 * without a file.
 *
 * Layout: A1 school name, A2 campus, A3 graduation date (DAY/MONTH/YEAR),
 * A4 school year; the header row (SEQUENCE, LAST NAME, GIVEN NAME, MIDDLE
 * NAME, LATIN HONOR, COURSE) and one graduate per row below it.
 */
class TemplateSheet
{
    /** The data table's header row; the column order is how cells map to fields. */
    public const COLUMN_HEADERS = ['SEQUENCE', 'LAST NAME', 'GIVEN NAME', 'MIDDLE NAME', 'LATIN HONOR', 'COURSE'];

    private const HONORS = ['CUM LAUDE', 'MAGNA CUM LAUDE', 'SUMMA CUM LAUDE'];

    private const BLANK_ROWS = 50;

    /**
     * An uploaded workbook's first sheet as a grid (see SpreadsheetReader).
     *
     * @return array<int, array<int, string>>|null null if the file cannot be read as .xlsx
     */
    public static function read(string $path): ?array
    {
        return SpreadsheetReader::readXlsx($path);
    }

    /**
     * The header fields and graduate rows of a template grid, or the first
     * problem found, written for the person who filled it in.
     *
     * @param  array<int, array<int, string>>  $grid
     * @return array{status: 'error', message: string}|array{status: 'success', school_name: string, campus: string, school_year: string, graduation_date: ?string, rows: list<array<string, mixed>>}
     */
    public static function parse(array $grid): array
    {
        $cell = fn (int $row, int $col): string => trim((string) ($grid[$row][$col] ?? ''));
        $schoolName = $cell(1, 1);
        $campus = $cell(2, 1);
        $dateRaw = $cell(3, 1);
        $yearRaw = $cell(4, 1);

        // Leftover placeholder text reads the same as blank.
        if (self::label($schoolName) === 'SCHOOL NAME') {
            $schoolName = '';
        }

        if (self::label($campus) === 'CAMPUS') {
            $campus = '';
        }

        if ($schoolName === '') {
            return self::error('The template is missing the school name in cell A1. Download the template for the correct school first.');
        }

        $graduationDate = self::parseDate($dateRaw);

        if ($dateRaw !== '' && self::label($dateRaw) !== 'DAY/MONTH/YEAR' && $graduationDate === null) {
            return self::error('The date of graduation in the template is not a valid date. Use the format DAY/MONTH/YEAR (for example 24/07/2025).');
        }

        $year = preg_match('/\d{4}/', $yearRaw, $found) ? (int) $found[0] : ($graduationDate !== null ? (int) substr($graduationDate, 0, 4) : null);

        if ($year === null || $year < 1901 || $year > 2155) {
            return self::error('The year in the template is missing or invalid. Enter a valid 4-digit year.');
        }

        $headerRow = null;

        foreach (array_keys($grid) as $rowNumber) {
            $matches = true;

            foreach (self::COLUMN_HEADERS as $index => $expected) {
                if (mb_strtoupper($cell($rowNumber, $index + 1)) !== $expected) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                $headerRow = $rowNumber;
                break;
            }
        }

        if ($headerRow === null) {
            return self::error('This does not look like the Latin Honor template. The SEQUENCE / LAST NAME / GIVEN NAME / MIDDLE NAME / LATIN HONOR / COURSE header row could not be found.');
        }

        $rows = [];
        $invalid = [];

        for ($rowNumber = $headerRow + 1; $rowNumber <= max(array_keys($grid)); $rowNumber++) {
            if (collect(range(2, 6))->every(fn (int $col) => $cell($rowNumber, $col) === '')) {
                continue;
            }

            $honor = self::normalizeHonor($cell($rowNumber, 5));

            if ($cell($rowNumber, 2) === '' || $cell($rowNumber, 3) === '' || $cell($rowNumber, 6) === '' || $honor === null) {
                $invalid[] = $rowNumber;

                continue;
            }

            // "LAST NAME, GIVEN NAME MIDDLE NAME", the surname first with a comma.
            $given = trim(preg_replace('/\s+/', ' ', $cell($rowNumber, 3).' '.$cell($rowNumber, 4)) ?? '');

            $rows[] = [
                'graduate_name' => mb_strtoupper(trim($cell($rowNumber, 2).', '.$given)),
                'course' => mb_strtoupper(trim(preg_replace('/\s+/', ' ', $cell($rowNumber, 6)) ?? '')),
                'latin_honor' => $honor,
                'graduation_date' => $graduationDate,
                'graduation_year' => $year,
                'source' => 'template',
            ];
        }

        if ($invalid !== []) {
            return self::error('Excel row(s) '.implode(', ', $invalid).' are missing a required field (last name, given name, course) or have an invalid Latin Honor value. Please fix and upload again.');
        }

        if ($rows === []) {
            return self::error('The template has no graduate records to import.');
        }

        return ['status' => 'success', 'school_name' => $schoolName, 'campus' => $campus, 'school_year' => (string) $year, 'graduation_date' => $graduationDate, 'rows' => $rows];
    }

    /**
     * The template's own date format is DAY/MONTH/YEAR, matched exactly so it
     * is never read as a US-style month-first date. ISO, a human date such as
     * "July 24, 2025" and an Excel serial day count are accepted too; any other
     * slash-separated value is refused rather than guessed.
     */
    public static function parseDate(string $raw): ?string
    {
        $raw = trim($raw);

        if ($raw === '' || self::label($raw) === 'DAY/MONTH/YEAR') {
            return null;
        }

        $dmy = \DateTime::createFromFormat('!d/m/Y', $raw);

        if ($dmy && $dmy->format('d/m/Y') === $raw) {
            return $dmy->format('Y-m-d');
        }

        if (str_contains($raw, '/')) {
            return null;
        }

        $iso = \DateTime::createFromFormat('!Y-m-d', $raw);

        if ($iso && $iso->format('Y-m-d') === $raw) {
            return $raw;
        }

        if (is_numeric($raw) && (float) $raw > 25569) {
            return gmdate('Y-m-d', (int) round(((float) $raw - 25569) * 86400));
        }

        $time = strtotime($raw);

        return $time !== false ? date('Y-m-d', $time) : null;
    }

    public static function normalizeHonor(string $raw): ?string
    {
        $honor = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $raw) ?? $raw));

        return in_array($honor, self::HONORS, true) ? $honor : null;
    }

    /**
     * An empty template for one school, written to a temp file the caller
     * sends and deletes. The school and campus are filled with the exact names
     * on file so a later upload always matches.
     */
    public static function build(string $schoolName, string $campus): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_template_'.bin2hex(random_bytes(6)).'.xlsx';
        $options = new WriterOptions;
        $options->setColumnWidth(32, 1);
        $options->setColumnWidth(20, 2, 4);
        $options->setColumnWidth(34, 3);
        $options->setColumnWidth(18, 5);
        $options->setColumnWidth(30, 6);

        $writer = new Writer($options);
        $writer->openToFile($path);

        $bold = (new Style)->withFontBold(true);
        $hint = (new Style)->withFontItalic(true)->withFontColor('666666');

        foreach ([[$schoolName, '(EXACT NAME ON FILE — DO NOT EDIT)'], [$campus, '(EXACT CAMPUS ON FILE — DO NOT EDIT)'], ['[DAY/MONTH/YEAR]', '(DATE OF GRADUATION, e.g. 24/07/2025)'], ['[YEAR]', '(4-DIGIT SCHOOL YEAR, e.g. 2025)']] as [$value, $note]) {
            $writer->addRow(Row::fromValues(['', '', ''])->withCells([
                Cell::fromValue($value, $bold),
                Cell::fromValue(''),
                Cell::fromValue($note, $hint),
            ]));
        }

        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValuesWithStyle(self::COLUMN_HEADERS, $bold));

        for ($sequence = 1; $sequence <= self::BLANK_ROWS; $sequence++) {
            $writer->addRow(Row::fromValues([$sequence]));
        }

        $writer->close();

        return $path;
    }

    private static function label(string $value): string
    {
        $value = preg_replace('/^\[|\]$/', '', trim($value)) ?? $value;

        return mb_strtoupper(trim($value));
    }

    /**
     * @return array{status: 'error', message: string}
     */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
