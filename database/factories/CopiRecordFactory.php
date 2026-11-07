<?php

namespace Database\Factories;

use App\Models\CopiRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CopiRecord>
 */
class CopiRecordFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'subjects' => [fake()->randomElement(CopiRecord::SUBJECTS)],
            'docket_no' => 'D-'.fake()->numerify('####'),
            'reso_no' => fake()->numerify('26####'),
            'date_reso' => fake()->date(),
            'decision' => 'Granted',
            'error' => fake()->word(),
            'correction' => fake()->word(),
        ];
    }
}
