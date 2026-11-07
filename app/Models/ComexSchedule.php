<?php

namespace App\Models;

use App\Enums\ComexExamType;
use Database\Factories\ComexScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A COMEX examination date with a fixed number of slots.
 */
#[Fillable(['exam_date', 'exam_type', 'total_slots', 'remarks', 'published', 'created_by'])]
class ComexSchedule extends Model
{
    /** @use HasFactory<ComexScheduleFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exam_date' => 'date:Y-m-d',
            'exam_type' => ComexExamType::class,
            'published' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ComexExaminee, $this>
     */
    public function examinees(): HasMany
    {
        return $this->hasMany(ComexExaminee::class, 'schedule_id');
    }

    /**
     * Slots held by examinees with an official receipt, and the slots left.
     * Needs `paid_count` from `withCount`, or counts it.
     */
    public function availableSlots(?int $paid = null): int
    {
        $paid ??= $this->examinees()->whereNotNull('or_no')->count();

        return max(0, $this->total_slots - $paid);
    }
}
