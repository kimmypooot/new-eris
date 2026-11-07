<?php

namespace App\Models;

use App\Enums\GraduateSource;
use App\Enums\LatinHonor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A graduate record removed from the database, kept so it can be restored
 * under its original id.
 */
#[Fillable(['original_id', 'upload_id', 'school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year', 'source', 'original_created_at', 'deleted_by', 'deleted_at', 'deleted_reason', 'deleted_via'])]
class HgeRecycledGraduate extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latin_honor' => LatinHonor::class,
            'source' => GraduateSource::class,
            'graduation_date' => 'date',
            'original_created_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
