<?php

namespace App\Support\Hge;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The application filing report as a workbook: one row per school, best filing
 * rate first, and a total. Written to a temp file the caller sends and deletes.
 */
class ReportWorkbooks
{
    /**
     * @param  array{total_on_record: int, total_applied: int, total_approved: int, filing_rate: float, approval_rate: float, schools: list<array<string, mixed>>}  $report
     */
    public static function filingReport(array $report, int $from, int $to): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_filing_report_'.bin2hex(random_bytes(6)).'.xlsx';
        $options = new Options;

        foreach ([34, 14, 12, 12, 14, 16] as $index => $width) {
            $options->setColumnWidth($width, $index + 1);
        }

        $writer = new Writer($options);
        $writer->openToFile($path);
        $bold = (new Style)->withFontBold(true);

        $writer->addRow(Row::fromValuesWithStyle(['APPLICATION FILING REPORT - '.($from === $to ? $from : "$from-$to")], $bold));
        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValuesWithStyle(['SCHOOL', 'ON RECORD', 'APPLIED', 'APPROVED', 'FILING RATE', 'APPROVAL RATE'], $bold));

        foreach ($report['schools'] as $school) {
            $writer->addRow(Row::fromValues([
                strtoupper($school['school_display']),
                $school['on_record'],
                $school['applied'],
                $school['approved'],
                $school['filing_rate'].'%',
                $school['approval_rate'].'%',
            ]));
        }

        $writer->addRow(Row::fromValuesWithStyle([
            'TOTAL',
            $report['total_on_record'],
            $report['total_applied'],
            $report['total_approved'],
            $report['filing_rate'].'%',
            $report['approval_rate'].'%',
        ], $bold));
        $writer->close();

        return $path;
    }
}
