<?php

namespace App\Http\Requests;

use App\Enums\LatinHonor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edits a saved graduate record. The year always follows the graduation date
 * when there is one (see `year()`), so the two can never disagree.
 */
class HgeGraduateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'graduate_name' => trim((string) $this->input('graduate_name')),
            'course' => trim((string) $this->input('course')),
            'graduation_date' => $this->input('graduation_date') ?: null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'graduate_name' => ['required', 'string', 'max:255'],
            'course' => ['present', 'string', 'max:255'],
            'latin_honor' => ['required', Rule::enum(LatinHonor::class)],
            'graduation_date' => ['nullable', 'date_format:Y-m-d'],
            'graduation_year' => ['required_without:graduation_date', 'nullable', 'integer', 'between:1901,2155'],
        ];
    }

    /**
     * The year to store: the date's year when there is a date.
     */
    public function year(): int
    {
        $date = $this->validated('graduation_date');

        return $date !== null ? (int) substr($date, 0, 4) : (int) $this->validated('graduation_year');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'graduate_name.required' => 'The graduate name is required.',
            'latin_honor.*' => 'Latin Honor must be one of the three recognised values.',
            'graduation_year.*' => 'Year graduated must be a valid 4-digit year.',
            'graduation_date.date_format' => 'Date of graduation must be a valid date.',
        ];
    }
}
