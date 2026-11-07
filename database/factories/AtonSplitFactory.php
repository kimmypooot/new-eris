<?php

namespace Database\Factories;

use App\Models\AtonSplit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AtonSplit>
 */
class AtonSplitFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $cseppt = (string) fake()->numerify('########');
        $name = strtoupper(str_replace(' ', '_', fake()->unique()->name()));
        $examNo = (string) fake()->numerify('######');
        $filename = "{$cseppt}_{$name}_{$examNo}.pdf";

        return [
            'cseppt' => $cseppt,
            'name' => $name,
            'exam_no' => $examNo,
            'filename' => $filename,
            'path' => 'aton/splits/'.$filename,
            'needs_review' => false,
        ];
    }

    public function needingReview(string $reason = AtonSplit::EXTRACTION_FAILED): static
    {
        return $this->state(fn () => ['needs_review' => true, 'review_reason' => $reason]);
    }
}
