<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds or edits a COMEX examinee. The same name and birth date cannot be
 * registered twice, on any date.
 */
class ComexExamineeRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('comex_examinees', 'name')
                ->where('date_birth', $this->input('date_birth'))
                ->ignore($this->route('examinee'))],
            'date_birth' => ['required', 'date_format:Y-m-d', 'before:today'],
            'email' => ['required', 'email', 'max:255'],
            'mobile_no' => ['required', 'string', 'max:32'],
            'agency' => ['required', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.unique' => 'An examinee with the same name and date of birth already exists.'];
    }
}
