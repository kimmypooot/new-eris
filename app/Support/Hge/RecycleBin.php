<?php

namespace App\Support\Hge;

use App\Models\HgeGraduate;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeRecycleItem;
use App\Models\User;

/**
 * Nothing removed from HGE is destroyed first: it moves to the recycle bin
 * (graduate records to their own table, everything else as a JSON snapshot)
 * so it can be restored under its original id. Callers run these inside the
 * same transaction as the delete.
 */
class RecycleBin
{
    /**
     * Copies a graduate record into the bin. `$via` is manual,
     * duplicate_cleanup or review_edit.
     */
    public static function archiveGraduate(HgeGraduate $graduate, ?User $by, string $reason, string $via = 'manual'): HgeRecycledGraduate
    {
        return HgeRecycledGraduate::create([
            'original_id' => $graduate->id,
            'upload_id' => $graduate->upload_id,
            'school_id' => $graduate->school_id,
            'graduate_name' => $graduate->graduate_name,
            'course' => $graduate->course,
            'latin_honor' => $graduate->latin_honor,
            'graduation_date' => $graduate->graduation_date,
            'graduation_year' => $graduate->graduation_year,
            'source' => $graduate->source,
            'original_created_at' => $graduate->created_at,
            'deleted_by' => $by?->id,
            'deleted_at' => now(),
            'deleted_reason' => $reason,
            'deleted_via' => $via,
        ]);
    }

    /**
     * Stores a snapshot of a removed upload, school or OCR keyword.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function archiveItem(string $type, int $originalId, string $label, string $details, array $payload, ?User $by, string $reason, ?string $binFile = null): HgeRecycleItem
    {
        return HgeRecycleItem::create([
            'item_type' => $type,
            'original_id' => $originalId,
            'label' => $label,
            'details' => $details,
            'payload' => $payload,
            'bin_file' => $binFile,
            'deleted_by' => $by?->id,
            'deleted_at' => now(),
            'deleted_reason' => $reason,
        ]);
    }

    /**
     * Whether a removal reason is plain text with at least one letter, so
     * "N/A", "-" or a bare number is not accepted.
     */
    public static function isValidReason(string $reason): bool
    {
        $reason = trim($reason);

        return $reason !== '' && preg_match('/^[A-Za-z0-9 ]+$/', $reason) === 1 && preg_match('/[A-Za-z]/', $reason) === 1;
    }
}
