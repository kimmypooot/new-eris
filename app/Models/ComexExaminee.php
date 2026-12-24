<?php

namespace App\Models;

use Database\Factories\ComexExamineeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Someone registered for a COMEX date. Paid once `or_no` is set.
 */
#[Fillable(['schedule_id', 'name', 'date_birth', 'email', 'mobile_no', 'agency', 'remarks', 'or_no', 'or_date', 'action_officer', 'file_path'])]
class ComexExaminee extends Model
{
    /** @use HasFactory<ComexExamineeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_birth' => 'date:Y-m-d',
            'or_date' => 'date:Y-m-d',
        ];
    }

    public function isPaid(): bool
    {
        return $this->or_no !== null && trim($this->or_no) !== '';
    }

    /**
     * @return BelongsTo<ComexSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ComexSchedule::class, 'schedule_id');
    }

    /**
     * What staff did to this examinee: the legacy "history" of an examinee.
     *
     * @return MorphMany<AuditLog, $this>
     */
    public function history(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject')->latest('id');
    }
}
