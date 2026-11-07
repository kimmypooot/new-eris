<?php

namespace App\Support\GreenCards;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * The scanned Green Cards, one image per person named like
 * "Abadines, Aurora T..jpg". There is no table: the folder is the database,
 * as it was in the legacy app, so a card is added by putting its file there
 * (see the `eris:import-greencards` command).
 */
class GreenCards
{
    public const DISK = 'greencards';

    private const PATTERN = '/^[^\/\\\\]+\.(jpe?g|png)$/i';

    /**
     * Every card: file name, the person's name, size and last modified.
     *
     * @return Collection<int, array{file: string, person: string, size: int, modified: string}>
     */
    public function all(): Collection
    {
        $disk = Storage::disk(self::DISK);

        return collect($disk->files())
            ->filter(fn (string $file) => preg_match(self::PATTERN, $file) === 1)
            ->map(fn (string $file) => [
                'file' => $file,
                'person' => preg_replace('/\.(jpe?g|png)$/i', '', $file),
                'size' => $disk->size($file),
                'modified' => date('Y-m-d H:i:s', $disk->lastModified($file)),
            ])
            ->values();
    }

    public function count(): int
    {
        return collect(Storage::disk(self::DISK)->files())->filter(fn (string $file) => preg_match(self::PATTERN, $file) === 1)->count();
    }

    /**
     * Whether `$file` is a card on disk. Only a bare file name qualifies, so a
     * request cannot name a path.
     */
    public function exists(string $file): bool
    {
        return preg_match(self::PATTERN, $file) === 1 && Storage::disk(self::DISK)->exists($file);
    }
}
