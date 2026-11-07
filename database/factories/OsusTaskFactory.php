<?php

namespace Database\Factories;

use App\Models\OsusTask;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OsusTask>
 */
class OsusTaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_key' => 't_'.Str::lower(Str::random(16)),
            'module' => 'duplicate_checker',
            'label' => fake()->words(3, true),
            'stage' => 'ready',
            'active' => false,
            'row_count' => 0,
            'payload' => [],
        ];
    }

    public function heldBy(User $user): static
    {
        return $this->state(fn () => [
            'stage' => 'working',
            'active' => true,
            'editor_id' => $user->id,
            'permission_owner_id' => $user->id,
        ]);
    }
}
