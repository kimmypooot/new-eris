<?php

namespace App\Models;

use Database\Factories\HgeApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The filing of a graduate's Latin Honor as an HGE application, and its
 * approval. One per graduate.
 */
#[Fillable(['graduate_id', 'applied_by', 'application_date', 'approved_at', 'approved_by'])]
class HgeApplication extends Model
{
    /** @use HasFactory<HgeApplicationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'application_date' => 'date',
            'approved_at' => 'date',
        ];
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /**
     * @return BelongsTo<HgeGraduate, $this>
     */
    public function graduate(): BelongsTo
    {
        return $this->belongsTo(HgeGraduate::class, 'graduate_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
