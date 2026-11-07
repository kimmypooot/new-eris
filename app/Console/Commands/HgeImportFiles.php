<?php

namespace App\Console\Commands;

use App\Models\HgeRecycleItem;
use App\Models\HgeUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Copies the legacy HGE storage folder (pdfs, templates, recycle_bin) onto the
 * hge disk, then lists the uploads whose file is still missing. Safe to run
 * again: a file already there with the same size is left alone.
 */
class HgeImportFiles extends Command
{
    private const FOLDERS = ['pdfs', 'templates', 'recycle_bin'];

    protected $signature = 'hge:import-files {path : The legacy HGE storage folder} {--dry-run : Report what would be copied without copying}';

    protected $description = 'Copy the legacy HGE list files onto the hge disk';

    public function handle(): int
    {
        $path = rtrim((string) $this->argument('path'), '/\\');

        if (! is_dir($path)) {
            $this->error("{$path} is not a folder.");

            return self::FAILURE;
        }

        $disk = Storage::disk('hge');
        $copied = $same = 0;

        foreach (self::FOLDERS as $folder) {
            if (! is_dir("{$path}/{$folder}")) {
                continue;
            }

            foreach (new \DirectoryIterator("{$path}/{$folder}") as $entry) {
                if (! $entry->isFile() || str_starts_with($entry->getFilename(), '.')) {
                    continue;
                }

                $target = "{$folder}/{$entry->getFilename()}";

                if ($disk->exists($target) && $disk->size($target) === $entry->getSize()) {
                    $same++;

                    continue;
                }

                if (! $this->option('dry-run')) {
                    $stream = fopen($entry->getPathname(), 'r');
                    $disk->writeStream($target, $stream);
                    fclose($stream);
                }

                $copied++;
            }
        }

        $this->info(($this->option('dry-run') ? 'Would copy' : 'Copied')." {$copied} file(s); {$same} already there.");

        $missing = HgeUpload::query()->pluck('path')->reject(fn (string $file) => $disk->exists($file));
        $binMissing = HgeRecycleItem::query()->whereNotNull('bin_file')->pluck('bin_file')->reject(fn (string $file) => $disk->exists("recycle_bin/{$file}"));

        if ($missing->isNotEmpty() || $binMissing->isNotEmpty()) {
            $this->warn("{$missing->count()} upload file(s) and {$binMissing->count()} recycle-bin file(s) are still missing.");
            $missing->take(10)->each(fn (string $file) => $this->line("  {$file}"));
        }

        return self::SUCCESS;
    }
}
