<?php

namespace Database\Factories;

use App\Enums\Eligibility;
use App\Models\SpelsEligible;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpelsEligible>
 */
class SpelsEligibleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'eligibility' => Eligibility::HonorGraduate,
            'certno' => (string) fake()->unique()->numberBetween(100000, 999999),
            'issue_date' => fake()->date(),
            'eff_date' => fake()->date(),
            'lname' => fake()->lastName(),
            'fname' => fake()->firstName(),
            'mname' => fake()->lastName(),
            'extname' => null,
            'birth_date' => fake()->date(),
            'birth_place' => fake()->city(),
        ];
    }
}
