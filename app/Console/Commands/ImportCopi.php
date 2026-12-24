<?php

namespace App\Console\Commands;

use App\Models\CopiRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy `copi_db` into `copi_records`. Reads the `legacy`
 * connection (LEGACY_DB_*) and never writes to it. Idempotent: rows keep
 * their legacy ids. The legacy `subject` is a comma-separated list of
 * title-cased values (e.g. "PLACE OF BIRTH, DATE OF BIRTH"); it is split
 * into the `subjects` JSON array the new schema uses. File paths keep the
 * legacy layout but drop the `uploads/` prefix, matching the new disk root.
 */
class ImportCopi extends Command
{
    protected $signature = 'eris:import-copi {--dry-run : Run it all, then roll back}';

    protected $description = 'Import the legacy COPI resolutions (read-only on the legacy database)';

    public function handle(): int
    {
        if (! config('database.connections.legacy.database')) {
            $this->error('Set LEGACY_DB_DATABASE to the legacy IMIS database first.');

            return self::FAILURE;
        }

        $legacy = DB::connection('legacy');

        if (! $legacy->getSchemaBuilder()->hasTable('copi_db')) {
            $this->error('copi_db is not in the legacy database.');

            return self::FAILURE;
        }

        $imported = 0;
        $dryRun = (bool) $this->option('dry-run');

        DB::connection(config('database.default'))->beginTransaction();

        foreach ($legacy->table('copi_db')->orderBy('id')->get() as $row) {
            $row = (array) $row;

            $subjects = collect(explode(',', (string) $row['subject']))
                ->map(fn ($s) => collect(CopiRecord::SUBJECTS)->first(
                    fn ($known) => strcasecmp($known, trim($s)) === 0
                ) ?? trim($s))
                ->values()
                ->all();

            $filePath = $row['file_path'] !== null && $row['file_path'] !== ''
                ? preg_replace('#^uploads/#', '', (string) $row['file_path'])
                : null;

            $record = CopiRecord::find($row['id']) ?? new CopiRecord;
            $record->id = $row['id'];
            $record->forceFill([
                'name' => $row['name'],
                'subjects' => $subjects,
                'docket_no' => $row['docket_no'],
                'reso_no' => $row['reso_no'],
                'date_reso' => $row['date_reso'],
                'decision' => $row['decision'],
                'error' => $row['error'],
                'correction' => $row['correction'],
                'remarks' => $row['remarks'] !== '' ? $row['remarks'] : null,
                'file_path' => $filePath,
            ])->save();

            $imported++;
        }

        if ($dryRun) {
            DB::connection(config('database.default'))->rollBack();
        } else {
            DB::connection(config('database.default'))->commit();
        }

        $this->info(($dryRun ? 'Would import' : 'Imported')." {$imported} copi_db row(s).");

        return self::SUCCESS;
    }
}
