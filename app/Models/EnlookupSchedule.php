<?php

namespace App\Models;

use App\Enums\ScheduleStatus;
use Database\Factories\EnlookupScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An examination whose examinee list ENLOOKUP serves.
 */
#[Fillable(['legacy_id', 'exam_title', 'exam_date', 'status', 'created_by'])]
class EnlookupSchedule extends Model
{
    /** @use HasFactory<EnlookupScheduleFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exam_date' => 'date',
            'status' => ScheduleStatus::class,
        ];
    }

    /**
     * @return HasMany<EnlookupExaminee, $this>
     */
    public function examinees(): HasMany
    {
        return $this->hasMany(EnlookupExaminee::class, 'schedule_id');
    }
}
