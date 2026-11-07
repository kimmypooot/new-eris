<?php

namespace App\Console\Commands;

use App\Support\Hge\Readiness;
use Illuminate\Console\Command;

/**
 * Whether this installation is ready to run the HGE module: data, files, queue,
 * tools and keys. Exits with an error when something that must work does not.
 */
class HgeReady extends Command
{
    protected $signature = 'hge:ready';

    protected $description = 'Check that the HGE module is ready to go live';

    public function handle(): int
    {
        $checks = (new Readiness)->run();

        $this->table(['Check', '', 'Detail'], collect($checks)->map(fn (array $check) => [
            $check['check'],
            ['ok' => 'ok', 'warn' => 'WARN', 'fail' => 'FAIL'][$check['status']],
            $check['detail'],
        ])->all());

        $failed = collect($checks)->where('status', Readiness::FAIL)->count();
        $warned = collect($checks)->where('status', Readiness::WARN)->count();

        if ($failed > 0) {
            $this->error("{$failed} check(s) failed: fix them before going live.");

            return self::FAILURE;
        }

        $this->info($warned > 0 ? "Ready, with {$warned} warning(s) to read." : 'Ready.');

        return self::SUCCESS;
    }
}
