<?php

namespace Database\Factories;

use App\Enums\ScheduleStatus;
use App\Models\EnlookupSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnlookupSchedule>
 */
class EnlookupScheduleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'exam_title' => 'Career Service Examination - '.fake()->monthName().' '.fake()->year(),
            'exam_date' => fake()->dateTimeBetween('now', '+6 months')->format('Y-m-d'),
            'status' => ScheduleStatus::Active,
        ];
    }
}
