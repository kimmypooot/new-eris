<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A course abbreviation an administrator added for the text and OCR readers.
 */
#[Fillable(['keyword', 'created_by'])]
class HgeOcrKeyword extends Model
{
    public const UPDATED_AT = null;
}
