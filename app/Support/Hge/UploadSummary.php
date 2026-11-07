<?php

namespace App\Support\Hge;

use App\Enums\UploadStatus;
use App\Models\HgeUpload;

/**
 * What the screens need to know about an upload: what it is, where it stands
 * and what can be done with it next.
 */
class UploadSummary
{
    /**
     * @return array<string, mixed>
     */
    public static function of(HgeUpload $upload): array
    {
        $extension = strtolower(pathinfo($upload->stored_filename, PATHINFO_EXTENSION));
        $isTemplate = $extension === 'xlsx';
        $stoppedPartWay = $upload->total_pages !== null && $upload->extracted_through_page > 0 && $upload->extracted_through_page < $upload->total_pages;

        return [
            'id' => $upload->id,
            'school' => trim(($upload->school?->school_name ?? '').'-'.($upload->school?->campus ?? ''), '-'),
            'school_year' => $upload->school_year,
            'original_filename' => $upload->original_filename,
            'upload_status' => $upload->extraction_status->value,
            'is_template' => $isTemplate,
            'is_image' => in_array($extension, ['jpg', 'jpeg', 'png'], true),
            'file_format' => strtoupper($extension),
            'total_pages' => $upload->total_pages,
            'extracted_through_page' => $upload->extracted_through_page,
            'can_extract' => ! $isTemplate && in_array($upload->extraction_status, [UploadStatus::Pending, UploadStatus::Failed], true),
            // Text or OCR can read any list that is not a loaded template or already saved, replacing a partial AI read.
            'can_fallback' => ! $isTemplate && $upload->extraction_status !== UploadStatus::Reviewed,
            'can_continue' => $stoppedPartWay,
        ];
    }

    /**
     * Whether a chunked AI read has stopped before the last page. Such an upload
     * must be finished before its rows can be reviewed.
     */
    public static function needsMoreReading(HgeUpload $upload): bool
    {
        return $upload->total_pages !== null && $upload->extracted_through_page < $upload->total_pages;
    }
}
