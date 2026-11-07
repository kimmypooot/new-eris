<?php

namespace Database\Factories;

use App\Models\HgeSchool;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HgeSchool>
 */
class HgeSchoolFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_name' => strtoupper(fake()->unique()->company()).' UNIVERSITY',
            'address' => fake()->address(),
            'campus' => '',
            'status' => 'active',
        ];
    }
}
