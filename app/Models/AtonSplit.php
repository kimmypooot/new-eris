<?php

namespace App\Models;

use Database\Factories\AtonSplitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One examinee's certificate: a single-page PDF named from its text.
 */
#[Fillable(['aton_upload_id', 'page', 'cseppt', 'name', 'exam_no', 'filename', 'path', 'signatory_name', 'signatory_title', 'printed_at', 'needs_review', 'review_reason'])]
class AtonSplit extends Model
{
    /** @use HasFactory<AtonSplitFactory> */
    use HasFactory;

    public const EXTRACTION_FAILED = 'extraction_failed';

    public const DUPLICATE_KEY = 'duplicate_key';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page' => 'integer',
            'needs_review' => 'boolean',
            'printed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AtonUpload, $this>
     */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(AtonUpload::class, 'aton_upload_id');
    }

    public function isSigned(): bool
    {
        return $this->signatory_name !== null;
    }
}
