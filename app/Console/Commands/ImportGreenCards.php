<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Copies the legacy "Database of Green Card" folder (`esd/files/Database of
 * Green Card` in the old ERIS) onto the greencards disk. Safe to run again:
 * a file already there with the same size is left alone.
 */
class ImportGreenCards extends Command
{
    protected $signature = 'eris:import-greencards {path : The legacy folder of Green Card images} {--dry-run : Report what would be copied without copying}';

    protected $description = 'Copy the legacy Green Card images onto the greencards disk';

    public function handle(): int
    {
        $path = rtrim((string) $this->argument('path'), '/\\');

        if (! is_dir($path)) {
            $this->error("{$path} is not a folder.");

            return self::FAILURE;
        }

        $disk = Storage::disk('greencards');
        $copied = $same = $skipped = 0;

        foreach (new \DirectoryIterator($path) as $entry) {
            if (! $entry->isFile()) {
                continue;
            }

            $name = $entry->getFilename();

            if (! preg_match('/\.(jpe?g|png)$/i', $name)) {
                $this->line("Skipped (not an image): {$name}");
                $skipped++;

                continue;
            }

            if ($disk->exists($name) && $disk->size($name) === $entry->getSize()) {
                $same++;

                continue;
            }

            if (! $this->option('dry-run')) {
                $stream = fopen($entry->getPathname(), 'r');
                $disk->writeStream($name, $stream);
                fclose($stream);
            }

            $copied++;
        }

        $this->info(($this->option('dry-run') ? 'Would copy' : 'Copied')." {$copied} image(s); {$same} already there; {$skipped} skipped.");

        return self::SUCCESS;
    }
}
