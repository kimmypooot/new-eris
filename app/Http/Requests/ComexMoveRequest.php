<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves examinees of one COMEX date to another.
 */
class ComexMoveRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $schedule = $this->route('schedule');

        return [
            'examinee_ids' => ['required', 'array', 'min:1'],
            'examinee_ids.*' => ['integer', Rule::exists('comex_examinees', 'id')->where('schedule_id', $schedule->id)],
            'to_schedule_id' => ['required', 'integer', 'exists:comex_schedules,id', Rule::notIn([$schedule->id])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['to_schedule_id.not_in' => 'Choose a different date.'];
    }
}
