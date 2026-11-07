<?php

namespace App\Support\Onsa;

use App\Enums\OnsaExam;
use App\Models\OnsaExaminee;
use App\Support\Csv\CsvFile;
use App\Support\Csv\ImportResult;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads an ONSA examinee CSV for one examination. Like the legacy import the
 * columns are positional, in this order: examinee number, last name, first
 * name, extension, middle name, middle initial, school, room, birth date,
 * birth place, sex/PWD. A header row is skipped if there is one. A repeated
 * examinee number updates that person instead of adding a second row.
 */
class OnsaImporter
{
    private const COLUMNS = ['examinee_no', 'lname', 'fname', 'ext_name', 'mname', 'minitial', 'school', 'room_no', 'birth_date', 'birth_place', 'pwd_status'];

    private const CHUNK = 500;

    public function import(OnsaExam $exam, UploadedFile $file): ImportResult
    {
        $result = new ImportResult;
        $batch = [];
        $first = true;

        DB::transaction(function () use ($exam, $file, $result, &$batch, &$first) {
            CsvFile::eachRow($file, function (array $cells, int $line) use ($exam, $result, &$batch, &$first) {
                $isFirst = $first;
                $first = false;

                if ($isFirst && preg_match('/examinee/i', $cells[0])) {
                    return;
                }

                $row = array_combine(self::COLUMNS, array_map(fn ($cell) => strip_tags($cell) ?: null, array_pad(array_slice($cells, 0, 11), 11, '')));

                if (! $row['examinee_no'] || ! $row['lname'] || ! $row['fname']) {
                    $result->reject($line, 'examinee number, last name and first name are required');

                    return;
                }

                $batch[$row['examinee_no']] = ['exam' => $exam->value, ...$row, 'created_at' => now(), 'updated_at' => now()];
                $result->imported++;

                if (count($batch) >= self::CHUNK) {
                    $this->save($batch);
                    $batch = [];
                }
            });

            if ($result->imported === 0) {
                throw ValidationException::withMessages(['csv_file' => 'The CSV file contains no valid rows.']);
            }

            $this->save($batch);
        });

        return $result;
    }

    /**
     * @param  array<string, array<string, mixed>>  $batch
     */
    private function save(array $batch): void
    {
        if ($batch !== []) {
            OnsaExaminee::upsert(array_values($batch), ['exam', 'examinee_no'], [...array_slice(self::COLUMNS, 1), 'updated_at']);
        }
    }
}
