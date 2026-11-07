<?php

namespace Database\Factories;

use App\Enums\UploadStatus;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HgeUpload>
 */
class HgeUploadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->lexify('list_????').'.pdf';

        return [
            'school_id' => HgeSchool::factory(),
            'school_year' => (string) fake()->numberBetween(2018, 2026),
            'original_filename' => $name,
            'stored_filename' => $name,
            'path' => "pdfs/{$name}",
            'file_size' => fake()->numberBetween(10_000, 900_000),
            'file_hash' => hash('sha256', $name),
            'upload_number' => 1,
            'extraction_status' => UploadStatus::Reviewed,
            'records_extracted' => 0,
        ];
    }
}
