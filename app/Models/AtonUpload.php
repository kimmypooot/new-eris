<?php

namespace App\Models;

use Database\Factories\AtonUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A multi-page certificate PDF and how far its splitting has got.
 */
#[Fillable(['original_name', 'path', 'size', 'status', 'total_pages', 'pages_done', 'written', 'flagged', 'failed', 'error_message', 'carry_over', 'uploaded_by', 'started_at', 'finished_at'])]
class AtonUpload extends Model
{
    /** @use HasFactory<AtonUploadFactory> */
    use HasFactory;

    public const QUEUED = 'queued';

    public const PROCESSING = 'processing';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'total_pages' => 'integer',
            'pages_done' => 'integer',
            'carry_over' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<AtonSplit, $this>
     */
    public function splits(): HasMany
    {
        return $this->hasMany(AtonSplit::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isWorking(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PROCESSING], true);
    }
}
