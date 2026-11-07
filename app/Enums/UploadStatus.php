<?php

namespace App\Enums;

/**
 * Where an uploaded school list stands: read by the extractor, then reviewed
 * and saved by a person (`Draft` while a review is saved but not finished).
 */
enum UploadStatus: string
{
    case Pending = 'pending';
    case Extracted = 'extracted';
    case Reviewed = 'reviewed';
    case Failed = 'failed';
    case Draft = 'draft';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * The Badge tone the staff screens use.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Reviewed => 'success',
            self::Failed => 'danger',
            self::Extracted, self::Draft => 'warning',
            self::Pending => 'neutral',
        };
    }
}
