<?php

namespace App\Support\Enlookup;

use App\Models\EnlookupExaminee;
use App\Models\EnlookupImportLog;
use App\Models\EnlookupSchedule;
use App\Models\User;
use App\Support\Csv\CsvFile;
use App\Support\Csv\ImportResult;
use DateTime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads an examinee CSV into a schedule. The header row must name `lname`,
 * `fname`, `mname`, `date_birth` (YYYY-MM-DD) and `examinee_no`, in any order.
 * A repeated examinee number updates that person. Invalid rows are skipped and
 * reported; if nothing in the file is valid, nothing is saved.
 */
class ExamineeImporter
{
    private const REQUIRED = ['lname', 'fname', 'mname', 'date_birth', 'examinee_no'];

    private const CHUNK = 500;

    public function import(EnlookupSchedule $schedule, UploadedFile $file, ?User $by): ImportResult
    {
        $result = new ImportResult;
        $columns = null;
        $batch = [];

        DB::transaction(function () use ($schedule, $file, $result, &$columns, &$batch) {
            CsvFile::eachRow($file, function (array $cells, int $line) use ($schedule, $result, &$columns, &$batch) {
                if ($columns === null) {
                    $columns = $this->columns($cells);

                    return;
                }

                $row = $this->row($cells, $columns, $line, $schedule, $result);

                if ($row !== null) {
                    $batch[$row['examinee_no']] = $row;
                    $result->imported++;
                }

                if (count($batch) >= self::CHUNK) {
                    $this->save($batch);
                    $batch = [];
                }
            });

            if ($columns === null) {
                throw ValidationException::withMessages(['csv_file' => 'The CSV file is empty or has no header row.']);
            }

            if ($result->imported === 0) {
                throw ValidationException::withMessages(['csv_file' => 'The CSV file contains no valid data rows.']);
            }

            $this->save($batch);
        });

        EnlookupImportLog::create([
            'schedule_id' => $schedule->id,
            'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'total_rows' => $result->total(),
            'imported_rows' => $result->imported,
            'skipped_rows' => $result->skipped,
            'imported_by' => $by?->id,
        ]);

        return $result;
    }

    /**
     * Maps column names to positions, or refuses a file that lacks any.
     *
     * @param  list<string>  $header
     * @return array<string, int>
     */
    private function columns(array $header): array
    {
        $columns = array_flip(array_map('strtolower', $header));
        $missing = array_diff(self::REQUIRED, array_keys($columns));

        if ($missing !== []) {
            throw ValidationException::withMessages(['csv_file' => 'The CSV is missing required columns: '.implode(', ', $missing).'.']);
        }

        return $columns;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, int>  $columns
     * @return array<string, mixed>|null
     */
    private function row(array $cells, array $columns, int $line, EnlookupSchedule $schedule, ImportResult $result): ?array
    {
        $value = fn (string $name): string => $cells[$columns[$name]] ?? '';

        $problems = [];
        foreach (['lname', 'fname', 'examinee_no'] as $required) {
            if ($value($required) === '') {
                $problems[] = "{$required} is empty";
            }
        }

        $birth = DateTime::createFromFormat('!Y-m-d', $value('date_birth'));
        if ($value('date_birth') === '') {
            $problems[] = 'date_birth is empty';
        } elseif ($birth === false || $birth->format('Y-m-d') !== $value('date_birth')) {
            $problems[] = 'date_birth format must be YYYY-MM-DD';
        }

        if ($problems !== []) {
            $result->reject($line, implode('; ', $problems));

            return null;
        }

        return [
            'schedule_id' => $schedule->id,
            'examinee_no' => strip_tags($value('examinee_no')),
            'lname' => strip_tags($value('lname')),
            'fname' => strip_tags($value('fname')),
            'mname' => strip_tags($value('mname')) ?: null,
            'date_birth' => $value('date_birth'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $batch
     */
    private function save(array $batch): void
    {
        if ($batch !== []) {
            EnlookupExaminee::upsert(array_values($batch), ['schedule_id', 'examinee_no'], ['lname', 'fname', 'mname', 'date_birth', 'updated_at']);
        }
    }
}
