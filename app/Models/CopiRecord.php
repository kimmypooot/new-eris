<?php

namespace App\Models;

use Database\Factories\CopiRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A resolution correcting an examinee's personal information.
 */
#[Fillable(['name', 'subjects', 'docket_no', 'reso_no', 'date_reso', 'decision', 'error', 'correction', 'remarks', 'file_path', 'created_by'])]
class CopiRecord extends Model
{
    /** @use HasFactory<CopiRecordFactory> */
    use HasFactory;

    /**
     * The things a correction can be about, as the legacy form offered them.
     *
     * @var list<string>
     */
    public const SUBJECTS = ['Place of Birth', 'Date of Birth', 'Last Name', 'First Name', 'Middle Name', 'Middle Initial', 'Gender', 'Suffix', 'Name'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subjects' => 'array',
            'date_reso' => 'date',
        ];
    }
}
