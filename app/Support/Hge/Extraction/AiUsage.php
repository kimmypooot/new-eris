<?php

namespace App\Support\Hge\Extraction;

use Illuminate\Support\Facades\Cache;

/**
 * The Gemini usage gauge. The free tier exposes no remaining-quota figure, so
 * this counts the calls this app sent today against an assumed per-key daily
 * cap (an estimate for an indicator, not Google's number). A real 429 pins the
 * gauge at "used up" for the rest of the day. Claude has no free-tier cap to
 * estimate, so it is not counted. Disposable state, kept in the cache.
 */
class AiUsage
{
    /** Approximate free-tier daily request cap per key, inferred from Google's own 429 text. */
    private const PER_KEY_DAILY_LIMIT = 20;

    private const EXHAUSTED_KEY = 'hge:gemini:exhausted_at';

    private const FRESH_SECONDS = 86400;

    public static function recordGeminiCall(): void
    {
        $key = 'hge:gemini:count:'.now()->toDateString();

        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key);
    }

    public static function markQuotaExhausted(): void
    {
        Cache::put(self::EXHAUSTED_KEY, now()->timestamp, self::FRESH_SECONDS);
    }

    public static function clearQuotaExhausted(): void
    {
        Cache::forget(self::EXHAUSTED_KEY);
    }

    public static function isQuotaExhausted(): bool
    {
        return Cache::has(self::EXHAUSTED_KEY);
    }

    /**
     * @return array{configured: bool, percent: int, count: int, limit: int}
     */
    public static function geminiStats(int $configuredKeys): array
    {
        if ($configuredKeys <= 0) {
            return ['configured' => false, 'percent' => 0, 'count' => 0, 'limit' => 0];
        }

        $limit = $configuredKeys * self::PER_KEY_DAILY_LIMIT;
        $count = self::isQuotaExhausted() ? $limit : (int) Cache::get('hge:gemini:count:'.now()->toDateString(), 0);

        return ['configured' => true, 'percent' => (int) min(100, round($count / $limit * 100)), 'count' => $count, 'limit' => $limit];
    }

    /**
     * The indicator state from how much is still assumed available:
     * 60% or more is available, 40% to 60% moderate, below 40% low.
     *
     * @return array{label: string, tone: string, available_percent: int}
     */
    public static function tier(int $usedPercent): array
    {
        $available = max(0, 100 - $usedPercent);

        return match (true) {
            $available >= 60 => ['label' => 'Available', 'tone' => 'success', 'available_percent' => $available],
            $available >= 40 => ['label' => 'Moderate usage', 'tone' => 'warning', 'available_percent' => $available],
            default => ['label' => 'Low availability', 'tone' => 'danger', 'available_percent' => $available],
        };
    }
}
