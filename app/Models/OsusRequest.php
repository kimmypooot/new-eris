<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request for the right to edit a task held by someone else.
 */
#[Fillable(['osus_task_id', 'requester_id', 'target_owner_id', 'previous_editor_id', 'reason', 'status', 'notified', 'transfer_notified', 'decided_by_id', 'decided_at', 'denial_reason'])]
class OsusRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'notified' => 'boolean',
            'transfer_notified' => 'boolean',
            'decided_at' => 'datetime',
        ];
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
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }
}
