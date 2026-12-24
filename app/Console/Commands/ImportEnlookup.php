<?php

namespace App\Console\Commands;

use App\Models\EnlookupExaminee;
use App\Models\EnlookupImportLog;
use App\Models\EnlookupSchedule;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy `enlookup_exam_schedules`, `enlookup_examinees` and
 * `enlookup_csv_import_logs` into their new tables. Reads the `legacy`
 * connection (LEGACY_DB_*) and never writes to it. Idempotent by
 * `legacy_id`, not the primary key, so it never collides with a schedule
 * created directly in the new app. `created_by`/`imported_by` are legacy
 * usernames, resolved against `users.username`; left null when no match.
 */
class ImportEnlookup extends Command
{
    protected $signature = 'eris:import-enlookup {--dry-run : Run it all, then roll back}';

    protected $description = 'Import the legacy ENLOOKUP schedules, examinees and import logs (read-only on the legacy database)';

    public function handle(): int
    {
        if (! config('database.connections.legacy.database')) {
            $this->error('Set LEGACY_DB_DATABASE to the legacy IMIS database first.');

            return self::FAILURE;
        }

        $legacy = DB::connection('legacy');

        if (! $legacy->getSchemaBuilder()->hasTable('enlookup_exam_schedules')) {
            $this->error('enlookup_exam_schedules is not in the legacy database.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $usersByUsername = User::query()->pluck('id', 'username');

        $connection = DB::connection(config('database.default'));
        $connection->beginTransaction();

        $schedules = 0;
        foreach ($legacy->table('enlookup_exam_schedules')->orderBy('id')->get() as $row) {
            $row = (array) $row;

            $schedule = EnlookupSchedule::firstOrNew(['legacy_id' => $row['id']]);
            $schedule->forceFill([
                'exam_title' => $row['exam_title'],
                'exam_date' => $row['exam_date'],
                'status' => $row['status'],
                'created_by' => $usersByUsername[$row['created_by']] ?? null,
            ])->save();

            $schedules++;
        }

        $scheduleIdsByLegacyId = EnlookupSchedule::query()->whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $examinees = 0;
        foreach ($legacy->table('enlookup_examinees')->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $scheduleId = $scheduleIdsByLegacyId[$row['schedule_id']] ?? null;

            if ($scheduleId === null) {
                continue;
            }

            EnlookupExaminee::updateOrCreate(
                ['schedule_id' => $scheduleId, 'examinee_no' => $row['examinee_no']],
                [
                    'lname' => $row['lname'],
                    'fname' => $row['fname'],
                    'mname' => $row['mname'],
                    'date_birth' => $row['date_birth'],
                ]
            );

            $examinees++;
        }

        $logs = 0;
        foreach ($legacy->table('enlookup_csv_import_logs')->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $scheduleId = $scheduleIdsByLegacyId[$row['schedule_id']] ?? null;

            if ($scheduleId === null) {
                continue;
            }

            $log = EnlookupImportLog::firstOrNew(['legacy_id' => $row['id']]);
            $log->forceFill([
                'schedule_id' => $scheduleId,
                'original_filename' => $row['original_filename'],
                'total_rows' => $row['total_rows'],
                'imported_rows' => $row['imported_rows'],
                'skipped_rows' => $row['skipped_rows'],
                'imported_by' => $usersByUsername[$row['imported_by']] ?? null,
            ])->save();

            $logs++;
        }

        if ($dryRun) {
            $connection->rollBack();
        } else {
            $connection->commit();
        }

        $verb = $dryRun ? 'Would import' : 'Imported';
        $this->info("{$verb} {$schedules} schedule(s), {$examinees} examinee(s), {$logs} import log(s).");

        return self::SUCCESS;
    }
}
