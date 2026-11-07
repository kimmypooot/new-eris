<?php

namespace Database\Factories;

use App\Enums\ComexExamType;
use App\Models\ComexSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ComexSchedule>
 */
class ComexScheduleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'exam_date' => fake()->unique()->dateTimeBetween('+1 week', '+1 year')->format('Y-m-d'),
            'exam_type' => fake()->randomElement(ComexExamType::cases()),
            'total_slots' => 30,
            'remarks' => null,
            'published' => true,
        ];
    }

    public function past(): static
    {
        return $this->state(fn () => ['exam_date' => fake()->unique()->dateTimeBetween('-1 year', '-1 week')->format('Y-m-d')]);
    }
}
