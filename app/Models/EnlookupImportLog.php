<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A record of one examinee CSV imported into a schedule.
 */
#[Fillable(['legacy_id', 'schedule_id', 'original_filename', 'total_rows', 'imported_rows', 'skipped_rows', 'imported_by'])]
class EnlookupImportLog extends Model {}
