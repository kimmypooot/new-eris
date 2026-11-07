<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * An upload, school or OCR keyword removed from HGE, kept as a JSON snapshot
 * that can be put back.
 */
#[Fillable(['item_type', 'original_id', 'label', 'details', 'payload', 'bin_file', 'deleted_by', 'deleted_at', 'deleted_reason'])]
class HgeRecycleItem extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'deleted_at' => 'datetime',
        ];
    }
}
