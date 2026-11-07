<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tells a task's owner that an administrator took it over.
 */
#[Fillable(['osus_task_id', 'target_owner_id', 'taken_by_id', 'notified'])]
class OsusTakeoverNotification extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['notified' => 'boolean'];
    }

    /**
     * @return BelongsTo<OsusTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(OsusTask::class, 'osus_task_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by_id');
    }
}
