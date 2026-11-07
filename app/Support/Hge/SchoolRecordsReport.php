<?php

namespace App\Support\Hge;

use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The School Records summary as an Excel file: per school, one line per
 * school year with the records extracted and the last date a list was
 * uploaded. Follows the school and school year filters of the page.
 */
class SchoolRecordsReport
{
    /**
     * @return list<array{school: string, years: list<array{school_year: string, records: int, last_uploaded: string}>}>
     */
    public static function rows(?int $schoolId, ?string $schoolYear): array
    {
        $query = DB::table('hge_uploads as u')->join('hge_schools as s', 's.id', '=', 'u.school_id')
            ->when($schoolId, fn ($q) => $q->where('u.school_id', $schoolId))
            ->when($schoolYear, fn ($q) => $q->where('u.school_year', $schoolYear))
            ->groupBy('s.id', 's.school_name', 's.campus', 'u.school_year')
            ->orderBy('s.school_name')->orderBy('s.campus')->orderBy('u.school_year')
            ->selectRaw('s.id as school_id, s.school_name, s.campus, u.school_year, SUM(u.records_extracted) as records, MAX(u.created_at) as last_uploaded');

        $bySchool = [];

        foreach ($query->get() as $row) {
            $bySchool[$row->school_id]['school'] ??= trim($row->school_name.'-'.trim((string) $row->campus), '-');
            $bySchool[$row->school_id]['years'][] = [
                'school_year' => (string) $row->school_year,
                'records' => (int) $row->records,
                'last_uploaded' => date('F j, Y', strtotime($row->last_uploaded)),
            ];
        }

        return array_values($bySchool);
    }

    /**
     * Writes the workbook to a temp file the caller sends and deletes.
     */
    public static function build(?int $schoolId, ?string $schoolYear): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_records_'.bin2hex(random_bytes(6)).'.xlsx';
        $options = new Options;
        $options->setColumnWidth(48, 1);
        $options->setColumnWidth(36, 2);
        $options->setColumnWidth(20, 3);
        $options->setColumnWidth(22, 4);

        $writer = new Writer($options);
        $writer->openToFile($path);
        $bold = (new Style)->withFontBold(true);

        $writer->addRow(Row::fromValuesWithStyle(['CIVIL SERVICE COMMISSION'], $bold));
        $writer->addRow(Row::fromValues(['Regional Office VIII']));
        $writer->addRow(Row::fromValues([date('d F Y')]));
        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValuesWithStyle(['SCHOOL', 'SCHOOL YEAR', 'RECORDS EXTRACTED', 'LAST DATE UPLOADED'], $bold));

        foreach (self::rows($schoolId, $schoolYear) as $school) {
            foreach ($school['years'] as $index => $year) {
                $writer->addRow(Row::fromValues([$index === 0 ? strtoupper($school['school']) : '', (int) $year['school_year'], $year['records'], strtoupper($year['last_uploaded'])]));
            }
        }

        $writer->close();

        return $path;
    }
}
