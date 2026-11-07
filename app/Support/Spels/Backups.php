<?php

namespace App\Support\Spels;

use App\Enums\Eligibility;
use App\Models\SpelsEligible;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Backups of the SPELS central database: a zip with one CSV per eligibility,
 * kept on the private disk. They hold personal data, so they are listed and
 * downloaded only through the app and are never emailed.
 */
class Backups
{
    private const DIRECTORY = 'spels-backups';

    /**
     * @return list<array{name: string, size: int, modified: string}>
     */
    public function all(): array
    {
        return collect(Storage::files(self::DIRECTORY))
            ->filter(fn (string $path) => str_ends_with($path, '.zip'))
            ->map(fn (string $path) => [
                'name' => basename($path),
                'size' => Storage::size($path),
                'modified' => date('Y-m-d H:i:s', Storage::lastModified($path)),
            ])
            ->sortByDesc('modified')
            ->values()
            ->all();
    }

    /**
     * Writes a backup and returns its file name.
     */
    public function create(): string
    {
        $name = 'spels-backup-'.now()->format('Ymd-His').'.zip';
        Storage::makeDirectory(self::DIRECTORY);

        $zip = new ZipArchive;
        $temporary = [];

        if ($zip->open(Storage::path(self::DIRECTORY.'/'.$name), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The backup file could not be created.');
        }

        foreach (Eligibility::cases() as $eligibility) {
            $path = tempnam(sys_get_temp_dir(), 'spels');
            $temporary[] = $path;
            $out = fopen($path, 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['certno', 'issue_date', 'eff_date', 'lname', 'fname', 'mname', 'extname', 'birth_date', 'birth_place'], ',', '"', '');

            SpelsEligible::query()->where('eligibility', $eligibility)->orderBy('id')->lazyById(1000)->each(fn (SpelsEligible $eligible) => fputcsv($out, [
                $eligible->certno, $eligible->issue_date?->toDateString(), $eligible->eff_date?->toDateString(), $eligible->lname, $eligible->fname,
                $eligible->mname, $eligible->extname, $eligible->birth_date?->toDateString(), $eligible->birth_place,
            ], ',', '"', ''));

            fclose($out);
            $zip->addFile($path, "{$eligibility->value}.csv");
        }

        $zip->close();
        array_map('unlink', $temporary);

        return $name;
    }

    /**
     * The storage path of a backup, or null if there is no such backup. Only
     * names this class wrote are accepted, so a request cannot reach elsewhere.
     */
    public function path(string $name): ?string
    {
        if (! preg_match('/^spels-backup-\d{8}-\d{6}\.zip$/', $name)) {
            return null;
        }

        return Storage::exists(self::DIRECTORY.'/'.$name) ? self::DIRECTORY.'/'.$name : null;
    }
}
