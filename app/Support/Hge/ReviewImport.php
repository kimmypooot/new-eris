<?php

namespace App\Support\Hge;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options as WriterOptions;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Bulk-adds graduates to a review from a spreadsheet: the quick fix when AI
 * or OCR misread a list. One graduate per row under the headers "Name of
 * Honor Graduate", "Course", "Honors Received" and "Date of Graduation"
 * (common alternatives are accepted, and the header row may be anywhere in the
 * first ten rows). The rows are only STAGED, marked as manual; nothing is saved
 * until the review is.
 */
class ReviewImport
{
    public const MAX_ROWS = 2000;

    private const HEADER_SCAN_ROWS = 10;

    public const HEADERS = ['Name of Honor Graduate', 'Course', 'Honors Received', 'Date of Graduation'];

    /** Header spellings (letters only, upper case) that mean each field. */
    private const ALIASES = [
        'name' => ['NAMEOFHONORGRADUATE', 'NAMEOFGRADUATE', 'GRADUATENAME', 'HONORGRADUATE', 'NAME'],
        'course' => ['COURSE', 'DEGREECOURSE', 'DEGREE', 'PROGRAM'],
        'honor' => ['HONORSRECEIVED', 'HONORRECEIVED', 'LATINHONOR', 'LATINHONORS', 'HONORS', 'HONOR'],
        'date' => ['DATEOFGRADUATION', 'GRADUATIONDATE', 'DATEGRADUATED', 'DATE'],
    ];

    /**
     * A row is skipped, and reported, when its name is missing or too long or its honor is not
     * one of the three. A missing or unreadable date does not skip the row: it is added without
     * a date (the year falls back to the upload's school year) and counted, to be fixed in review.
     *
     * @param  array<int, array<int, string>>  $grid  see SpreadsheetReader
     * @return array{ok: false, error: string}|array{ok: true, rows: list<array<string, mixed>>, skipped: list<array{row: int, reason: string}>, undated: int}
     */
    public static function parse(array $grid, ?int $fallbackYear): array
    {
        $columns = null;
        $headerRow = 0;

        foreach ($grid as $rowNumber => $cells) {
            if ($rowNumber > self::HEADER_SCAN_ROWS) {
                break;
            }

            $found = [];

            foreach ($cells as $column => $value) {
                $key = preg_replace('/[^A-Z]/', '', mb_strtoupper($value));

                foreach (self::ALIASES as $field => $names) {
                    if (! isset($found[$field]) && in_array($key, $names, true)) {
                        $found[$field] = $column;
                    }
                }
            }

            if (isset($found['name'], $found['honor'])) {
                $columns = $found;
                $headerRow = $rowNumber;
                break;
            }
        }

        if ($columns === null) {
            return ['ok' => false, 'error' => 'The header row was not found. The first row must have: Name of Honor Graduate, Course, Honors Received, Date of Graduation.'];
        }

        $rows = [];
        $skipped = [];
        $undated = 0;

        foreach ($grid as $rowNumber => $cells) {
            if ($rowNumber <= $headerRow) {
                continue;
            }

            $cell = fn (string $field): string => isset($columns[$field]) ? trim($cells[$columns[$field]] ?? '') : '';
            $name = self::clean($cell('name'));
            $course = self::clean($cell('course'));
            $honorRaw = self::clean($cell('honor'));
            $dateRaw = $cell('date');

            if ($name === '' && $course === '' && $honorRaw === '' && $dateRaw === '') {
                continue;
            }

            if ($name === '' || mb_strlen($name) > 255) {
                $skipped[] = ['row' => $rowNumber, 'reason' => $name === '' ? 'The name is missing.' : 'The name is too long.'];

                continue;
            }

            $honor = TemplateSheet::normalizeHonor(preg_replace('/[^A-Za-z ]/', '', $honorRaw) ?? '');

            if ($honor === null) {
                $skipped[] = ['row' => $rowNumber, 'reason' => $honorRaw === '' ? 'The honor received is missing.' : 'The honor received is not Cum Laude, Magna Cum Laude or Summa Cum Laude.'];

                continue;
            }

            $date = $dateRaw !== '' ? TemplateSheet::parseDate($dateRaw) : null;
            $undated += $date === null ? 1 : 0;

            $rows[] = [
                'graduate_name' => $name,
                'course' => mb_substr($course, 0, 255),
                'latin_honor' => $honor,
                'graduation_date' => $date,
                'graduation_year' => $date !== null ? (int) substr($date, 0, 4) : (int) $fallbackYear,
                'source' => 'manual',
            ];

            if (count($rows) > self::MAX_ROWS) {
                return ['ok' => false, 'error' => 'The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.'];
            }
        }

        if ($rows === [] && $skipped === []) {
            return ['ok' => false, 'error' => 'The file has no rows under the header.'];
        }

        return ['ok' => true, 'rows' => $rows, 'skipped' => $skipped, 'undated' => $undated];
    }

    /**
     * A header-only workbook to fill in and upload, written to a temp file the caller sends and deletes.
     */
    public static function buildTemplate(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_review_import_'.bin2hex(random_bytes(6)).'.xlsx';
        $options = new WriterOptions;
        $options->setColumnWidth(40, 1);
        $options->setColumnWidth(36, 2);
        $options->setColumnWidth(22, 3);
        $options->setColumnWidth(22, 4);

        $writer = new Writer($options);
        $writer->openToFile($path);
        $writer->addRow(Row::fromValuesWithStyle(self::HEADERS, (new Style)->withFontBold(true)));
        $writer->close();

        return $path;
    }

    private static function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
