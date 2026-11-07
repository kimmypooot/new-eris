<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Adds an OCR course keyword. The text is compiled into the course-detection
 * pattern of the text and OCR readers (quoted, so it can never break it);
 * keeping it to letters, digits, periods, hyphens and spaces keeps every
 * keyword a plausible degree abbreviation.
 */
class HgeKeywordRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['keyword' => mb_strtoupper(trim((string) $this->input('keyword')))]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'keyword' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9.\- ]+$/', 'unique:hge_ocr_keywords,keyword'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'keyword.regex' => 'A keyword may only contain letters, numbers, periods, hyphens and spaces.',
            'keyword.unique' => 'This course keyword already exists.',
        ];
    }
}
