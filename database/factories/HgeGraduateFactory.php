<?php

namespace Database\Factories;

use App\Enums\LatinHonor;
use App\Models\HgeGraduate;
use App\Models\HgeUpload;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HgeGraduate>
 */
class HgeGraduateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $date = fake()->dateTimeBetween('-8 years', '-1 year');

        return [
            'upload_id' => HgeUpload::factory(),
            'school_id' => fn (array $attributes) => HgeUpload::find($attributes['upload_id'])->school_id,
            'graduate_name' => strtoupper(fake()->lastName().', '.fake()->firstName()),
            'course' => 'BACHELOR OF SCIENCE IN INFORMATION TECHNOLOGY',
            'latin_honor' => fake()->randomElement(LatinHonor::cases()),
            'graduation_date' => $date,
            'graduation_year' => (int) $date->format('Y'),
        ];
    }
}
