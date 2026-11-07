<?php

namespace App\Support\Hge;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Backups of the HGE data: a zip with one CSV per table, kept on the private
 * `hge` disk. They hold personal data, so they are listed and downloaded only
 * through the app (administrators), every action is audited, and they are never
 * emailed. The old app dumped its whole database after asking for a password
 * again; here the data lives in the shared ERIS database, so the backup is of the
 * HGE tables only, and a whole-database backup stays the server's own routine.
 */
class Backups
{
    private const DIRECTORY = 'backups';

    /** The tables in the backup, in the order they reference one another. */
    public const TABLES = [
        'hge_schools', 'hge_uploads', 'hge_graduates', 'hge_applications', 'hge_drafts', 'hge_recycled_graduates',
        'hge_recycle_items', 'hge_bulk_review_items', 'hge_duplicate_findings', 'hge_ocr_keywords', 'hge_settings',
    ];

    /**
     * @return list<array{name: string, size: int, modified: string}>
     */
    public function all(): array
    {
        $disk = Storage::disk('hge');

        return collect($disk->files(self::DIRECTORY))
            ->filter(fn (string $path) => str_ends_with($path, '.zip'))
            ->map(fn (string $path) => ['name' => basename($path), 'size' => $disk->size($path), 'modified' => date('Y-m-d H:i:s', $disk->lastModified($path))])
            ->sortByDesc('name')->values()->all();
    }

    /**
     * Writes a backup and returns its file name.
     */
    public function create(): string
    {
        $disk = Storage::disk('hge');
        $name = 'hge-backup-'.now()->format('Ymd-His').'.zip';
        $disk->makeDirectory(self::DIRECTORY);

        $zip = new ZipArchive;
        $temporary = [];

        if ($zip->open($disk->path(self::DIRECTORY.'/'.$name), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The backup file could not be created.');
        }

        foreach (self::TABLES as $table) {
            $path = tempnam(sys_get_temp_dir(), 'hge');
            $temporary[] = $path;
            $out = fopen($path, 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $headerWritten = false;

            foreach (DB::table($table)->orderBy($table === 'hge_settings' ? 'key' : 'id')->lazy(1000) as $row) {
                $values = (array) $row;

                if (! $headerWritten) {
                    fputcsv($out, array_keys($values), ',', '"', '');
                    $headerWritten = true;
                }

                fputcsv($out, $values, ',', '"', '');
            }

            fclose($out);
            $zip->addFile($path, "{$table}.csv");
        }

        $zip->close();
        array_map('unlink', $temporary);

        return $name;
    }

    /**
     * The storage path of a backup, or null. Only names this class wrote are accepted,
     * so a request cannot reach anywhere else.
     */
    public function path(string $name): ?string
    {
        if (! preg_match('/^hge-backup-\d{8}-\d{6}\.zip$/', $name)) {
            return null;
        }

        return Storage::disk('hge')->exists(self::DIRECTORY.'/'.$name) ? self::DIRECTORY.'/'.$name : null;
    }
}
