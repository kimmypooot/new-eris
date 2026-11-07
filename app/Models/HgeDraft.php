<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A review in progress, saved so it can be resumed: the staged rows of one upload.
 */
#[Fillable(['upload_id', 'rows', 'removals', 'saved_by'])]
class HgeDraft extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rows' => 'array', 'removals' => 'array'];
    }

    /**
     * @return BelongsTo<HgeUpload, $this>
     */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(HgeUpload::class, 'upload_id');
    }
}
