<?php

namespace App\Http\Requests;

use App\Enums\ScheduleStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds or edits an ENLOOKUP examination schedule.
 */
class ScheduleRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'exam_title' => ['required', 'string', 'max:255'],
            'exam_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::enum(ScheduleStatus::class)],
        ];
    }
}
