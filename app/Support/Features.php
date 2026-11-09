<?php

namespace App\Support;

use App\Models\FeatureSetting;
use App\Models\User;

/**
 * The features an administrator can switch on or off (`config('eris.features')`).
 * A feature that is off disappears from the sidebar and the dashboard and its
 * routes answer 403, because App\Support\Modules leaves it out of every layout.
 * The switch lives in `feature_settings`; without a row the configured default
 * applies. A key that is not a registered feature is never switched off.
 */
class Features
{
    /** @var array<string, bool>|null */
    private ?array $stored = null;

    public function enabled(string $feature): bool
    {
        $features = config('eris.features', []);

        if (! isset($features[$feature])) {
            return true;
        }

        return $this->stored()[$feature] ?? (bool) $features[$feature]['default'];
    }

    /**
     * Every registered feature with its current state, for the settings page.
     *
     * @return list<array{key: string, label: string, description: string, enabled: bool}>
     */
    public function all(): array
    {
        $features = [];

        foreach (config('eris.features', []) as $key => $feature) {
            $features[] = [
                'key' => $key,
                'label' => $feature['label'],
                'description' => $feature['description'],
                'enabled' => $this->enabled($key),
            ];
        }

        return $features;
    }

    public function exists(string $feature): bool
    {
        return isset(config('eris.features', [])[$feature]);
    }

    public function set(string $feature, bool $enabled, ?User $user = null): void
    {
        FeatureSetting::updateOrCreate(['key' => $feature], ['enabled' => $enabled, 'updated_by' => $user?->id]);

        $this->stored = null;
    }

    /**
     * @return array<string, bool>
     */
    private function stored(): array
    {
        return $this->stored ??= FeatureSetting::query()->pluck('enabled', 'key')->map(fn ($enabled) => (bool) $enabled)->all();
    }
}
