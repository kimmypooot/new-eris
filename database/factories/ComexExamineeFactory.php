<?php

namespace Database\Factories;

use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ComexExaminee>
 */
class ComexExamineeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'schedule_id' => ComexSchedule::factory(),
            'name' => fake()->unique()->name(),
            'date_birth' => fake()->dateTimeBetween('-60 years', '-18 years')->format('Y-m-d'),
            'email' => fake()->unique()->safeEmail(),
            'mobile_no' => fake()->numerify('09#########'),
            'agency' => fake()->company(),
        ];
    }

    public function paid(): static
    {
        return $this->state(fn () => ['or_no' => (string) fake()->unique()->numberBetween(1000000, 9999999), 'or_date' => now()->toDateString()]);
    }
}
