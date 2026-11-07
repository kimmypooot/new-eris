<?php

namespace App\Support\Hge\Extraction;

use Carbon\CarbonImmutable;

/**
 * The AI key slots from config/hge.php (five, each tied to a provider, Gemini
 * or Claude). A key with a passed expiry date is left out (it still works on
 * the date itself). Claude slots are tried first, then Gemini; neighbouring
 * slots of one provider form a segment that provider's extractor rotates
 * through, and the first segment that returns rows wins.
 */
class AiKeySlots
{
    public const PROVIDERS = ['gemini', 'claude'];

    private const WARN_DAYS = 7;

    /**
     * The slots with a key that has not expired, in slot order.
     *
     * @return list<array{slot: int, provider: string, key: string}>
     */
    public static function usable(?CarbonImmutable $today = null): array
    {
        $usable = [];

        foreach (self::all($today) as $slot) {
            if ($slot['key'] !== '' && $slot['expiry_state'] !== 'expired') {
                $usable[] = ['slot' => $slot['slot'], 'provider' => $slot['provider'], 'key' => $slot['key']];
            }
        }

        return $usable;
    }

    /**
     * The usable slots grouped into the provider segments to try, Claude first.
     *
     * @return list<array{provider: string, keys: list<string>}>
     */
    public static function segments(?CarbonImmutable $today = null): array
    {
        $slots = self::usable($today);
        $claude = array_values(array_filter($slots, fn (array $slot) => $slot['provider'] === 'claude'));
        $others = array_values(array_filter($slots, fn (array $slot) => $slot['provider'] !== 'claude'));

        $segments = [];

        foreach ([...$claude, ...$others] as $slot) {
            $last = array_key_last($segments);

            if ($last !== null && $segments[$last]['provider'] === $slot['provider']) {
                $segments[$last]['keys'][] = $slot['key'];
            } else {
                $segments[] = ['provider' => $slot['provider'], 'keys' => [$slot['key']]];
            }
        }

        return $segments;
    }

    /**
     * Every slot for the status card: the key masked to its last four
     * characters (a key is never sent to the browser), provider and expiry.
     *
     * @return list<array{slot: int, provider: string, configured: bool, masked: ?string, expires: ?string, expiry_state: string, days_left: ?int, key: string}>
     */
    public static function all(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $slots = [];

        foreach (config('hge.ai.slots') as $index => $config) {
            $key = trim((string) ($config['key'] ?? ''));
            $provider = in_array($config['provider'] ?? null, self::PROVIDERS, true) ? $config['provider'] : 'gemini';
            $expires = self::parseExpiry($config['expires'] ?? null);
            $state = self::expiryState($expires, $today);

            $slots[] = [
                'slot' => $index + 1,
                'provider' => $provider,
                'configured' => $key !== '',
                'masked' => $key === '' ? null : (strlen($key) > 4 ? '••••'.substr($key, -4) : str_repeat('•', strlen($key))),
                'expires' => $expires,
                'expiry_state' => $state['state'],
                'days_left' => $state['days_left'],
                'key' => $key,
            ];
        }

        return $slots;
    }

    /**
     * @return array{state: 'none'|'ok'|'soon'|'expired', days_left: ?int}
     */
    public static function expiryState(?string $expires, CarbonImmutable $today): array
    {
        if ($expires === null) {
            return ['state' => 'none', 'days_left' => null];
        }

        $daysLeft = (int) $today->startOfDay()->diffInDays(CarbonImmutable::parse($expires)->startOfDay(), false);

        return ['state' => $daysLeft < 0 ? 'expired' : ($daysLeft <= self::WARN_DAYS ? 'soon' : 'ok'), 'days_left' => $daysLeft];
    }

    private static function parseExpiry(mixed $value): ?string
    {
        $value = trim((string) $value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * Gives the next provider's turn half of what is left of the time budget,
     * so a slow first provider cannot leave the fallback with no time at all.
     */
    public static function segmentDeadline(float $now, float $overallDeadline, bool $hasLaterSegment): float
    {
        $remaining = max(0.0, $overallDeadline - $now);

        return $hasLaterSegment ? $now + $remaining / 2 : $overallDeadline;
    }
}
