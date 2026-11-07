<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved signatory (name and title) to choose when signing certificates.
 */
#[Fillable(['name', 'title'])]
class AtonSignatory extends Model {}
