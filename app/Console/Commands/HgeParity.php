<?php

namespace App\Console\Commands;

use App\Support\Hge\ParityCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Compares the legacy HGE database with the imported data, for the cutover.
 * Read-only on both sides; exits with an error when anything differs.
 */
class HgeParity extends Command
{
    protected $signature = 'hge:parity {--database= : The legacy HGE database (default HGE_LEGACY_DB_DATABASE)} {--differences : Show only the checks that differ}';

    protected $description = 'Check the imported HGE data against the legacy database';

    public function handle(): int
    {
        $database = $this->option('database') ?: config('hge.legacy.database');

        if (! $database) {
            $this->error('Name the legacy database with --database or HGE_LEGACY_DB_DATABASE.');

            return self::FAILURE;
        }

        config(['database.connections.legacy.database' => $database]);
        DB::purge('legacy');

        $checks = (new ParityCheck(DB::connection('legacy')))->run();
        $shown = $this->option('differences') ? array_filter($checks, fn (array $check) => ! $check['ok']) : $checks;

        $this->table(['Check', 'Legacy', 'ERIS', ''], collect($shown)->map(fn (array $check) => [$check['check'], $check['legacy'], $check['imported'], $check['ok'] ? 'ok' : 'DIFFERS'])->values()->all());

        if (ParityCheck::passed($checks)) {
            $this->info(count($checks).' checks, all match.');

            return self::SUCCESS;
        }

        $this->error(count(array_filter($checks, fn (array $check) => ! $check['ok'])).' of '.count($checks).' checks differ. If the legacy app was still in use, run hge:import again and re-check.');

        return self::FAILURE;
    }
}
