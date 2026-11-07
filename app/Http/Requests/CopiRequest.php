<?php

namespace App\Http\Requests;

use App\Models\CopiRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds or edits a COPI record. The resolution file is required when adding
 * and optional when editing (it then replaces the old one).
 */
class CopiRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'subjects' => ['required', 'array', 'min:1'],
            'subjects.*' => ['string', Rule::in(CopiRecord::SUBJECTS)],
            'docket_no' => ['required', 'string', 'max:255'],
            'reso_no' => ['required', 'string', 'max:255'],
            'date_reso' => ['required', 'date_format:Y-m-d'],
            'decision' => ['required', 'string', 'max:255'],
            'error' => ['required', 'string', 'max:255'],
            'correction' => ['required', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:255'],
            'resolution_file' => [$this->isMethod('post') ? 'required' : 'nullable', 'file', 'extensions:pdf,doc,docx', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'resolution_file.extensions' => 'Only PDF, DOC and DOCX files are allowed.',
            'resolution_file.max' => 'The file exceeds the 10 MB limit.',
        ];
    }
}
