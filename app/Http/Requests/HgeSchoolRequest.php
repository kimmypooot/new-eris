<?php

namespace App\Http\Requests;

use App\Models\HgeSchool;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds or edits an HGE school. Names, addresses and campuses are kept in
 * upper case, as the lists themselves print them; a school and campus pair
 * may exist only once.
 */
class HgeSchoolRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'school_name' => mb_strtoupper(trim((string) $this->input('school_name'))),
            'address' => mb_strtoupper(trim((string) $this->input('address'))),
            'campus' => mb_strtoupper(trim((string) $this->input('campus'))),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var HgeSchool|null $school */
        $school = $this->route('school');

        return [
            'school_name' => ['required', 'string', 'max:255', Rule::unique('hge_schools', 'school_name')->where('campus', $this->input('campus'))->ignore($school?->id)],
            'address' => ['required', 'string', 'max:500'],
            'campus' => ['present', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'school_name.unique' => 'A school with this name and campus already exists.',
            'address.required' => 'The school address is required.',
        ];
    }
}
