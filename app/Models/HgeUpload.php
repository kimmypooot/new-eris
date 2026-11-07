<?php

namespace App\Models;

use App\Enums\UploadStatus;
use Database\Factories\HgeUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One uploaded school list (PDF, image or Excel template). `path` is relative
 * to the `hge` disk.
 */
#[Fillable(['school_id', 'school_year', 'original_filename', 'stored_filename', 'path', 'file_size', 'file_hash', 'uploaded_by', 'upload_number', 'extraction_status', 'records_extracted', 'total_pages', 'extracted_through_page'])]
class HgeUpload extends Model
{
    /** @use HasFactory<HgeUploadFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'extraction_status' => UploadStatus::class,
            'file_size' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<HgeSchool, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(HgeSchool::class, 'school_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return HasMany<HgeGraduate, $this>
     */
    public function graduates(): HasMany
    {
        return $this->hasMany(HgeGraduate::class, 'upload_id');
    }

    /**
     * @return HasOne<HgeDraft, $this>
     */
    public function draft(): HasOne
    {
        return $this->hasOne(HgeDraft::class, 'upload_id');
    }
}
