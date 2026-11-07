<?php

namespace Database\Factories;

use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HgeApplication>
 */
class HgeApplicationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'graduate_id' => HgeGraduate::factory(),
            'application_date' => fake()->dateTimeBetween('-1 year', 'now'),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => ['approved_at' => $attributes['application_date']]);
    }
}
