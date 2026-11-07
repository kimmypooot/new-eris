<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A module setting an administrator can change. API keys are never stored
 * here; they come from the environment.
 */
#[Fillable(['key', 'value', 'updated_by'])]
class HgeSetting extends Model
{
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';
}
