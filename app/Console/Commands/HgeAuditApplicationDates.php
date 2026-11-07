<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\HgeApplication;
use App\Support\Hge\ApplicationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Finds applications whose date applied or date approved is in a year before
 * the graduate's graduation year (the rule new filings are held to). A dry run
 * unless --apply is given; applying saves a CSV copy first, then removes those
 * applications, which puts the graduates back to "not applied". Editing a
 * graduation date afterwards is not re-checked against an existing
 * application, so this is how leftovers are found.
 */
class HgeAuditApplicationDates extends Command
{
    protected $signature = 'hge:audit-application-dates {--apply : Save a CSV copy, then remove the applications that break the rule}';

    protected $description = 'List (or remove) HGE applications dated before the applicant graduated';

    public function handle(): int
    {
        $invalid = ApplicationService::datedBeforeGraduation();

        if ($invalid->isEmpty()) {
            $this->info('Every application is dated in or after the year its graduate graduated.');

            return self::SUCCESS;
        }

        $this->table(['Application', 'Graduate', 'Graduated', 'Applied', 'Approved'], $invalid->map(fn (HgeApplication $application) => [
            $application->id,
            $application->graduate->graduate_name,
            ApplicationService::graduationYear($application->graduate),
            $application->application_date->toDateString(),
            $application->approved_at?->toDateString() ?? '—',
        ])->values()->all());

        if (! $this->option('apply')) {
            $this->warn("{$invalid->count()} application(s) break the rule. Run again with --apply to save a CSV copy and remove them.");

            return self::SUCCESS;
        }

        $copy = 'reports/application_dates_removed_'.now()->format('Ymd_His').'.csv';
        $lines = $invalid->map(fn (HgeApplication $a) => implode(',', [$a->id, $a->graduate_id, '"'.str_replace('"', '""', $a->graduate->graduate_name).'"', ApplicationService::graduationYear($a->graduate), $a->application_date->toDateString(), $a->approved_at?->toDateString(), $a->applied_by, $a->approved_by]));
        Storage::disk('hge')->put($copy, implode("\n", ['application_id,graduate_id,graduate_name,graduation_year,application_date,approved_at,applied_by,approved_by', ...$lines])."\n");

        DB::transaction(fn () => HgeApplication::whereIn('id', $invalid->pluck('id'))->delete());
        AuditLog::record('hge.application.invalid_removed', after: ['count' => $invalid->count(), 'copy' => $copy]);

        $this->info("{$invalid->count()} application(s) removed. A copy was saved to the hge disk: {$copy}");

        return self::SUCCESS;
    }
}
