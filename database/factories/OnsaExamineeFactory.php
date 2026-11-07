<?php

namespace Database\Factories;

use App\Enums\OnsaExam;
use App\Models\OnsaExaminee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnsaExaminee>
 */
class OnsaExamineeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'exam' => OnsaExam::Professional,
            'examinee_no' => (string) fake()->unique()->numberBetween(1, 999999),
            'lname' => fake()->lastName(),
            'fname' => fake()->firstName(),
            'mname' => fake()->lastName(),
            'minitial' => fake()->randomLetter(),
            'school' => fake()->company(),
            'room_no' => (string) fake()->numberBetween(1, 40),
            'birth_date' => fake()->date(),
            'birth_place' => fake()->city(),
            'pwd_status' => fake()->randomElement(['M', 'F']),
        ];
    }
}
