<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * An applicant from a bulk filing file that could not be matched with
 * confidence and waits for a person to file, approve or dismiss it.
 */
#[Fillable(['person_key', 'last_name', 'first_name', 'mi', 'middle_name', 'ext_name', 'application_date', 'reason', 'candidate_ids', 'source_filename', 'file_row', 'status', 'created_by', 'resolved_by', 'resolved_at', 'resolved_graduate_id'])]
class HgeBulkReviewItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'application_date' => 'date',
            'candidate_ids' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * "LAST, FIRST MIDDLE EXT" (the middle name, else the initial) for display.
     */
    public function displayName(): string
    {
        $middle = $this->middle_name !== '' ? $this->middle_name : $this->mi;

        return trim("{$this->last_name}, {$this->first_name}".($middle !== '' ? " {$middle}" : '').($this->ext_name !== '' ? " {$this->ext_name}" : ''));
    }
}
