<?php

namespace App\Models;

use App\Enums\GraduateSource;
use App\Enums\LatinHonor;
use Database\Factories\HgeGraduateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A graduate holding a Latin Honor, as read from an uploaded list and
 * confirmed by a person.
 */
#[Fillable(['upload_id', 'school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year', 'source'])]
class HgeGraduate extends Model
{
    /** @use HasFactory<HgeGraduateFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latin_honor' => LatinHonor::class,
            'source' => GraduateSource::class,
            'graduation_date' => 'date',
            'graduation_year' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<HgeUpload, $this>
     */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(HgeUpload::class, 'upload_id');
    }

    /**
     * @return BelongsTo<HgeSchool, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(HgeSchool::class, 'school_id');
    }

    /**
     * @return HasOne<HgeApplication, $this>
     */
    public function application(): HasOne
    {
        return $this->hasOne(HgeApplication::class, 'graduate_id');
    }
}
