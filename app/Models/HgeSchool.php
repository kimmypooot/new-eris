<?php

namespace App\Models;

use Database\Factories\HgeSchoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school and campus that submits Latin Honor graduate lists (HGE).
 */
#[Fillable(['school_name', 'address', 'campus', 'status'])]
class HgeSchool extends Model
{
    /** @use HasFactory<HgeSchoolFactory> */
    use HasFactory;

    /**
     * @return HasMany<HgeUpload, $this>
     */
    public function uploads(): HasMany
    {
        return $this->hasMany(HgeUpload::class, 'school_id');
    }

    /**
     * @return HasMany<HgeGraduate, $this>
     */
    public function graduates(): HasMany
    {
        return $this->hasMany(HgeGraduate::class, 'school_id');
    }
}
