<?php

namespace App\Models;

use Database\Factories\EnlookupExamineeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person on an ENLOOKUP schedule.
 */
#[Fillable(['schedule_id', 'examinee_no', 'lname', 'fname', 'mname', 'date_birth'])]
class EnlookupExaminee extends Model
{
    /** @use HasFactory<EnlookupExamineeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['date_birth' => 'date'];
    }

    /**
     * @return BelongsTo<EnlookupSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(EnlookupSchedule::class, 'schedule_id');
    }
}
