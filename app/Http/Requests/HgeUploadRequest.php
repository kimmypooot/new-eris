<?php

namespace App\Http\Requests;

use App\Support\Hge\UploadService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Uploads a school's list (a PDF or a JPG/PNG photo). The school is picked
 * from the list or, for one not on it yet, typed by name. The file type is
 * judged by its content, never its file name.
 */
class HgeUploadRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'school_id' => ['nullable', 'integer', 'exists:hge_schools,id'],
            'school_name' => ['nullable', 'required_without:school_id', 'string', 'max:255'],
            'school_year' => ['required', 'regex:/^\d{1,9}$/'],
            'file' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:'.(UploadService::MAX_BYTES / 1024)],
            'confirm_duplicate' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'school_name.required_without' => 'Pick a school, or type its name.',
            'school_year.regex' => 'The school year must contain numbers only.',
            'file.mimetypes' => 'Only PDF, JPG/JPEG or PNG files are accepted.',
            'file.max' => 'The file exceeds the maximum allowed size of 20 MB.',
        ];
    }
}
