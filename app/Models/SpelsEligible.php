<?php

namespace App\Models;

use App\Enums\Eligibility;
use Database\Factories\SpelsEligibleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone granted a special eligibility, with the certificate they hold.
 */
#[Fillable(['eligibility', 'certno', 'issue_date', 'eff_date', 'lname', 'fname', 'mname', 'extname', 'birth_date', 'birth_place'])]
class SpelsEligible extends Model
{
    /** @use HasFactory<SpelsEligibleFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'eligibility' => Eligibility::class,
            'issue_date' => 'date:Y-m-d',
            'eff_date' => 'date:Y-m-d',
            'birth_date' => 'date:Y-m-d',
        ];
    }
}
