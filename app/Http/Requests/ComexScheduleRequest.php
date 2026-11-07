<?php

namespace App\Http\Requests;

use App\Enums\ComexExamType;
use App\Models\ComexSchedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds or edits a COMEX date. Slots cannot drop below the paid examinees.
 */
class ComexScheduleRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var ComexSchedule|null $schedule */
        $schedule = $this->route('schedule');
        $paid = $schedule?->examinees()->whereNotNull('or_no')->count() ?? 0;

        return [
            'exam_date' => ['required', 'date_format:Y-m-d', Rule::unique('comex_schedules', 'exam_date')->ignore($schedule)],
            'exam_type' => ['required', Rule::enum(ComexExamType::class)],
            'total_slots' => ['required', 'integer', 'min:'.max(1, $paid), 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'exam_date.unique' => 'There is already a COMEX schedule on that date.',
            'total_slots.min' => 'The slots cannot be fewer than the examinees who have paid (:min).',
        ];
    }
}
