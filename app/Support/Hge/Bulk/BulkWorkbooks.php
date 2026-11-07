<?php

namespace App\Support\Hge\Bulk;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The two workbooks of the bulk filing: the template to fill in, and the review
 * file that lists what the preview could not file. Each is written to a temp
 * file the caller sends and deletes.
 */
class BulkWorkbooks
{
    public const TEMPLATE_HEADERS = ['CoEIssueDate', 'LName', 'FName', 'MI', 'MName', 'ExtName'];

    /**
     * The template: an instruction block, then the header row (row 6) the parser looks for.
     */
    public static function template(): string
    {
        [$writer, $path, $bold] = self::open('hge_bulk_template_', [16, 24, 26, 8, 24, 10]);
        $note = (new Style)->withFontItalic(true)->withFontColor('666666');

        $writer->addRow(Row::fromValuesWithStyle(['Bulk update of HGE applications: one row per applicant'], $bold));
        $writer->addRow(Row::fromValuesWithStyle(['CoEIssueDate = date applied (for example 4/2/2024 or 2024-04-02). LName, FName and CoEIssueDate are required.'], $note));
        $writer->addRow(Row::fromValuesWithStyle(['MI and MName are optional. Enter _ in MI or MName when the applicant has no middle name. ExtName is JR., SR., II, III or IV (optional).'], $note));
        $writer->addRow(Row::fromValuesWithStyle(['Do not change or remove the header row below. Keep all data on this first sheet.'], $note));
        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValuesWithStyle(self::TEMPLATE_HEADERS, $bold));
        $writer->close();

        return $path;
    }

    /**
     * The applicants the preview could not file, and the rows it could not read.
     * Nothing in it was filed.
     *
     * @param  list<array<string, mixed>>  $review
     * @param  list<array{row: int, message: string, name: string}>  $invalid
     */
    public static function reviewReport(array $review, array $invalid): string
    {
        [$writer, $path, $bold] = self::open('hge_bulk_review_', [12, 14, 22, 22, 6, 20, 6, 60, 70]);

        $writer->addRow(Row::fromValuesWithStyle(['Bulk update: items needing review (nothing in this file was filed)'], $bold));
        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValuesWithStyle(['ROW IN FILE', 'DATE APPLIED', 'LAST NAME', 'FIRST NAME', 'MI', 'MIDDLE NAME', 'EXT', 'ISSUE', 'POSSIBLE SAVED RECORDS'], $bold));

        foreach ($review as $item) {
            $person = $item['person'];
            $writer->addRow(Row::fromValues([(int) $person['row'], $person['date'], $person['last'], $person['first'], $person['mi'], $person['middle'], $person['ext'], $item['reason'], implode(' || ', array_column($item['saved'], 'name'))]));
        }

        foreach ($invalid as $item) {
            $writer->addRow(Row::fromValues([(int) $item['row'], '', $item['name'], '', '', '', '', "Row not read: {$item['message']}", '']));
        }

        $writer->close();

        return $path;
    }

    /**
     * @param  list<int>  $widths
     * @return array{0: Writer, 1: string, 2: Style}
     */
    private static function open(string $prefix, array $widths): array
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(6)).'.xlsx';
        $options = new Options;

        foreach ($widths as $index => $width) {
            $options->setColumnWidth($width, $index + 1);
        }

        $writer = new Writer($options);
        $writer->openToFile($path);

        return [$writer, $path, (new Style)->withFontBold(true)];
    }
}
