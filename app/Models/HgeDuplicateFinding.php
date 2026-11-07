<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A duplicate an administrator confirmed and removed, kept against the
 * original record it duplicated.
 */
#[Fillable(['original_graduate_id', 'upload_id', 'duplicate_name', 'school', 'course', 'latin_honor', 'graduation_year', 'graduation_date', 'source_filename', 'confirmed_by', 'found_at'])]
class HgeDuplicateFinding extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'graduation_date' => 'date',
            'found_at' => 'datetime',
        ];
    }
}
