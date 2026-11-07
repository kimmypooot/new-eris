<?php

namespace Database\Factories;

use App\Models\AtonUpload;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AtonUpload>
 */
class AtonUploadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->word().'.pdf';

        return [
            'original_name' => $name,
            'path' => 'aton/files/'.Str::lower(Str::random(12)).'.pdf',
            'size' => 1000,
            'status' => AtonUpload::DONE,
        ];
    }
}
