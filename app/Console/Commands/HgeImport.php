<?php

namespace App\Console\Commands;

use App\Support\Hge\LegacyImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy HGE database (hge_masterlist) into the hge_* tables.
 * Safe to run again: rows keep their legacy ids and are updated in place.
 */
class HgeImport extends Command
{
    protected $signature = 'hge:import {--database= : The legacy HGE database (default HGE_LEGACY_DB_DATABASE)} {--dry-run : Run it all, then roll back}';

    protected $description = 'Import the legacy HGE (Latin Honor) database';

    public function handle(): int
    {
        $database = $this->option('database') ?: config('hge.legacy.database');

        if (! $database) {
            $this->error('Name the legacy database with --database or HGE_LEGACY_DB_DATABASE.');

            return self::FAILURE;
        }

        config(['database.connections.legacy.database' => $database]);
        DB::purge('legacy');

        $dryRun = (bool) $this->option('dry-run');
        // The legacy app wrote its times in Philippine time; read them back the same way.
        DB::connection('legacy')->statement("SET time_zone = '+08:00'");
        $report = (new LegacyImporter(DB::connection('legacy')))->run($dryRun);

        $this->table(
            ['Table', 'Read', $dryRun ? 'Would add' : 'Added'],
            collect($report['counts'])->map(fn (array $count, string $table) => [$table, $count['read'], $count['added']])->values()->all(),
        );

        if ($report['unmapped_users'] !== []) {
            $this->warn('No ERIS user yet for: '.implode(', ', $report['unmapped_users']).'. Their rows have no user until they sign in through IMIS; run this import again afterwards.');
        }

        if ($report['skipped_settings'] !== []) {
            $this->warn('Not copied (secrets, set them in .env as HGE_AI_KEY_n): '.implode(', ', $report['skipped_settings']).'.');
        }

        $this->info($dryRun ? 'Dry run: nothing was saved.' : 'Import finished.');

        return self::SUCCESS;
    }
}
