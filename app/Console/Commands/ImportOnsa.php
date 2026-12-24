<?php

namespace App\Console\Commands;

use App\Enums\OnsaExam;
use App\Models\OnsaExaminee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy `db_onsa_{prof,subprof,foe,poe,bclte}` tables into the
 * single `onsa_examinees` table, tagged by `exam`. Reads the `legacy`
 * connection (LEGACY_DB_*) and never writes to it. Idempotent on
 * (exam, examinee_no): a repeated examinee number updates that person
 * instead of duplicating, unlike the legacy import.
 */
class ImportOnsa extends Command
{
    protected $signature = 'eris:import-onsa {--dry-run : Run it all, then roll back}';

    protected $description = 'Import the legacy ONSA examinees (read-only on the legacy database)';

    private const NULLABLE_FIELDS = ['ext_name', 'mname', 'minitial', 'school', 'room_no', 'birth_date', 'birth_place', 'pwd_status'];

    public function handle(): int
    {
        if (! config('database.connections.legacy.database')) {
            $this->error('Set LEGACY_DB_DATABASE to the legacy IMIS database first.');

            return self::FAILURE;
        }

        $legacy = DB::connection('legacy');
        $dryRun = (bool) $this->option('dry-run');
        $connection = DB::connection(config('database.default'));
        $connection->beginTransaction();

        $imported = 0;

        foreach (OnsaExam::cases() as $exam) {
            $table = "db_onsa_{$exam->value}";

            if (! $legacy->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            foreach ($legacy->table($table)->orderBy('id')->get() as $row) {
                $row = (array) $row;

                $attributes = [
                    'lname' => $row['lname'],
                    'fname' => $row['fname'],
                    'ext_name' => $row['ext_name'],
                    'mname' => $row['mname'],
                    'minitial' => $row['minitial'],
                    'school' => $row['school'],
                    'room_no' => $row['roomno'],
                    'birth_date' => $row['birth_date'],
                    'birth_place' => $row['birth_place'],
                    'pwd_status' => $row['pwd_status'],
                ];

                foreach (self::NULLABLE_FIELDS as $field) {
                    if ($attributes[$field] === '') {
                        $attributes[$field] = null;
                    }
                }

                OnsaExaminee::updateOrCreate(
                    ['exam' => $exam, 'examinee_no' => (string) $row['examinee_no']],
                    $attributes
                );

                $imported++;
            }
        }

        if ($dryRun) {
            $connection->rollBack();
        } else {
            $connection->commit();
        }

        $this->info(($dryRun ? 'Would import' : 'Imported')." {$imported} examinee(s).");

        return self::SUCCESS;
    }
}
