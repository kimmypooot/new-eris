<?php

namespace Database\Factories;

use App\Models\EnlookupExaminee;
use App\Models\EnlookupSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnlookupExaminee>
 */
class EnlookupExamineeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'schedule_id' => EnlookupSchedule::factory(),
            'examinee_no' => (string) fake()->unique()->numberBetween(1, 999999),
            'lname' => fake()->lastName(),
            'fname' => fake()->firstName(),
            'mname' => fake()->lastName(),
            'date_birth' => fake()->date(),
        ];
    }
}
