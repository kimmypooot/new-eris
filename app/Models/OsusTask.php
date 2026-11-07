<?php

namespace App\Models;

use Database\Factories\OsusTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One piece of work in an OSUS tool, held by one editor at a time. The
 * editor is who is working it now; the permission owner is who may hand it
 * over (they are the same person after a grant or a takeover).
 */
#[Fillable(['task_key', 'module', 'label', 'stage', 'editor_id', 'permission_owner_id', 'uploader_id', 'active', 'row_count', 'payload'])]
class OsusTask extends Model
{
    /** @use HasFactory<OsusTaskFactory> */
    use HasFactory;

    public const STAGES = ['ready', 'working', 'idle'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'row_count' => 'integer',
            'payload' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'editor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function permissionOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'permission_owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    /**
     * @return HasMany<OsusRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(OsusRequest::class);
    }

    /**
     * The person who may hand the task over: its permission owner, else its editor.
     */
    public function ownerId(): ?int
    {
        return $this->permission_owner_id ?? $this->editor_id;
    }
}
