<?php

namespace App\Console\Commands;

use App\Enums\Eligibility;
use App\Models\SpelsEligible;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy `db_{hge,boe,cat1,cat2,bhw,bns,edp,sme1st,sme2nd,preference}`
 * tables into `spels_eligibles`, tagged by `eligibility`. Reads the `legacy`
 * connection (LEGACY_DB_*) and never writes to it. Dates are `d-M-y`
 * ("03-Jan-11"). Idempotent on (eligibility, certno), matching the existing
 * CSV importer's rule that a repeated certificate number updates that
 * person. A certificate number reused for a *different* person (a legacy
 * data error, confirmed rare) is skipped and counted rather than guessed at.
 */
class ImportSpels extends Command
{
    protected $signature = 'eris:import-spels {--dry-run : Run it all, then roll back}';

    protected $description = 'Import the legacy SPELS central database of eligibles (read-only on the legacy database)';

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
        $skipped = 0;

        foreach (Eligibility::cases() as $eligibility) {
            $table = "db_{$eligibility->value}";

            if (! $legacy->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            foreach ($legacy->table($table)->orderBy('id')->get() as $row) {
                $row = (array) $row;

                $existing = SpelsEligible::where('eligibility', $eligibility)->where('certno', $row['certno'])->first();

                if ($existing !== null && ($existing->lname !== $row['lname'] || $existing->fname !== $row['fname'])) {
                    $skipped++;

                    continue;
                }

                SpelsEligible::updateOrCreate(
                    ['eligibility' => $eligibility, 'certno' => $row['certno']],
                    [
                        'issue_date' => $this->date($row['issuedate']),
                        'eff_date' => $this->date($row['effdate']),
                        'lname' => $row['lname'],
                        'fname' => $row['fname'],
                        'mname' => $row['mname'] !== '' ? $row['mname'] : null,
                        'extname' => $row['extname'] !== '' ? $row['extname'] : null,
                        'birth_date' => $this->date($row['bdate']),
                        'birth_place' => $row['pbirth'] !== '' ? $row['pbirth'] : null,
                    ]
                );

                $imported++;
            }
        }

        if ($dryRun) {
            $connection->rollBack();
        } else {
            $connection->commit();
        }

        $verb = $dryRun ? 'Would import' : 'Imported';
        $this->info("{$verb} {$imported} eligible(s) ({$skipped} skipped: certificate number reused for a different person).");

        return self::SUCCESS;
    }

    private function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('d-M-y', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
