<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A spreadsheet handed to an OSUS tool, kept on the private disk. The legacy
 * app pruned these after seven days; a prune command comes with the first tool.
 */
#[Fillable(['upload_key', 'module', 'filename', 'path', 'uploaded_by'])]
class OsusTaskUpload extends Model {}
