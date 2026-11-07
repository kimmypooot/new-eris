<?php

namespace App\Support\Hge\Extraction;

use Illuminate\Support\Facades\Cache;

/**
 * Where one upload's extraction stands, for the page that polls it while the
 * queued job runs. UI-only state with no value once extraction finishes, so it
 * lives in the cache (30 minutes), not the database.
 */
class ExtractionProgress
{
    private const TTL_SECONDS = 1800;

    /** A "running" state older than this is a job that died; a new run may start. */
    private const STALE_SECONDS = 420;

    /**
     * @return array{state: 'running'|'done'|'error', percent: int, label: string, message: ?string, has_more: bool, updated_at: int}|null
     */
    public static function read(int $uploadId): ?array
    {
        return Cache::get(self::key($uploadId));
    }

    public static function running(int $uploadId, int $percent, string $label): void
    {
        self::put($uploadId, 'running', $percent, $label, null, true);
    }

    public static function done(int $uploadId, string $message): void
    {
        self::put($uploadId, 'done', 100, 'Finished', $message, false);
    }

    public static function failed(int $uploadId, string $message): void
    {
        self::put($uploadId, 'error', 0, 'Stopped', $message, false);
    }

    public static function clear(int $uploadId): void
    {
        Cache::forget(self::key($uploadId));
    }

    /**
     * Whether a job for this upload is running right now.
     */
    public static function isRunning(int $uploadId): bool
    {
        $progress = self::read($uploadId);

        return $progress !== null && $progress['state'] === 'running' && (time() - $progress['updated_at']) < self::STALE_SECONDS;
    }

    private static function put(int $uploadId, string $state, int $percent, string $label, ?string $message, bool $hasMore): void
    {
        Cache::put(self::key($uploadId), [
            'state' => $state,
            'percent' => max(0, min(100, $percent)),
            'label' => $label,
            'message' => $message,
            'has_more' => $hasMore,
            'updated_at' => time(),
        ], self::TTL_SECONDS);
    }

    private static function key(int $uploadId): string
    {
        return "hge:extraction:{$uploadId}";
    }
}
