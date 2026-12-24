<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy `comex_slots`, `comex_examinees` and
 * `comex_examinee_logs` into their new tables. Reads the `legacy`
 * connection (LEGACY_DB_*) and never writes to it.
 *
 * - Schedules are matched by `exam_date` (globally unique in both schemas).
 * - An examinee's `type_exam` is often blank in the legacy data and is
 *   never trusted; the schedule is found by `date_exam` alone.
 * - An examinee with no matching schedule date, or a blank name or date
 *   of birth, is skipped and counted (not failed): 36 such rows predate
 *   the earliest schedule on record, and a further 66 have a name but no
 *   recorded birth date.
 * - A log whose `examinee_id` no longer exists in `comex_examinees` is
 *   skipped and counted.
 * - Idempotent: schedules by `exam_date`, examinees by
 *   (schedule_id, name, date_birth), logs by the legacy log id kept in
 *   `AuditLog.after.legacy_log_id`.
 */
class ImportComex extends Command
{
    protected $signature = 'eris:import-comex {--dry-run : Run it all, then roll back}';

    protected $description = 'Import the legacy COMEX schedules, examinees and examinee logs (read-only on the legacy database)';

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

        $schedules = 0;
        foreach ($legacy->table('comex_slots')->orderBy('id')->get() as $row) {
            $row = (array) $row;

            $schedule = ComexSchedule::firstOrNew(['exam_date' => $row['date']]);
            $schedule->forceFill([
                'exam_type' => strtolower((string) $row['type_exam']),
                'total_slots' => (int) $row['total_slots'],
                'remarks' => $row['remarks'] !== '' ? $row['remarks'] : null,
                'published' => $row['publish_status'] !== 'Inactive',
            ])->save();

            $schedules++;
        }

        $scheduleIdsByDate = ComexSchedule::query()->pluck('id', 'exam_date');

        $examinees = 0;
        $skippedExaminees = 0;
        $examineeIdsByLegacyId = [];

        foreach ($legacy->table('comex_examinees')->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $scheduleId = $scheduleIdsByDate[$row['date_exam']] ?? null;

            if ($scheduleId === null || trim((string) $row['name']) === '' || trim((string) $row['dbirth']) === '') {
                $skippedExaminees++;

                continue;
            }

            $filePath = $row['app_filepath'] !== '' ? preg_replace('#^uploads/#', 'comex/', (string) $row['app_filepath']) : null;
            $orDate = $row['date_orno'] !== '0000-00-00' && $row['date_orno'] !== '' ? $row['date_orno'] : null;

            $examinee = ComexExaminee::updateOrCreate(
                ['schedule_id' => $scheduleId, 'name' => $row['name'], 'date_birth' => $row['dbirth']],
                [
                    'email' => $row['email'],
                    'mobile_no' => $row['mobileno'],
                    'agency' => $row['agency'],
                    'remarks' => $row['remarks'] !== '' ? $row['remarks'] : null,
                    'or_no' => $row['orno'] !== '' ? $row['orno'] : null,
                    'or_date' => $orDate,
                    'action_officer' => $row['action_officer'] !== '' ? $row['action_officer'] : null,
                    'file_path' => $filePath,
                ]
            );

            $examineeIdsByLegacyId[$row['id']] = $examinee->id;
            $examinees++;
        }

        $alreadyLogged = AuditLog::query()
            ->where('action', 'comex.examinee.legacy_note')
            ->get()
            ->map(fn ($log) => $log->after['legacy_log_id'] ?? null)
            ->filter()
            ->flip();

        $logs = 0;
        $skippedLogs = 0;

        foreach ($legacy->table('comex_examinee_logs')->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $examineeId = $examineeIdsByLegacyId[$row['examinee_id']] ?? null;

            if ($examineeId === null || isset($alreadyLogged[$row['id']])) {
                $skippedLogs++;

                continue;
            }

            AuditLog::create([
                'action' => 'comex.examinee.legacy_note',
                'subject_type' => (new ComexExaminee)->getMorphClass(),
                'subject_id' => $examineeId,
                'after' => ['note' => $row['action'], 'legacy_log_id' => $row['id']],
                'created_at' => $row['timestamp'],
            ]);

            $logs++;
        }

        if ($dryRun) {
            $connection->rollBack();
        } else {
            $connection->commit();
        }

        $verb = $dryRun ? 'Would import' : 'Imported';
        $this->info("{$verb} {$schedules} schedule(s), {$examinees} examinee(s) ({$skippedExaminees} skipped), {$logs} log(s) ({$skippedLogs} skipped).");

        return self::SUCCESS;
    }
}
