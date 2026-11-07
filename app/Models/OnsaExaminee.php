<?php

namespace App\Models;

use App\Enums\OnsaExam;
use Database\Factories\OnsaExamineeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An examinee with a Notice of School Assignment.
 */
#[Fillable(['exam', 'examinee_no', 'lname', 'fname', 'ext_name', 'mname', 'minitial', 'school', 'room_no', 'birth_date', 'birth_place', 'pwd_status'])]
class OnsaExaminee extends Model
{
    /** @use HasFactory<OnsaExamineeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['exam' => OnsaExam::class];
    }
}
