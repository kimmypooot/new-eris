<?php

namespace App\Http\Requests;

use App\Support\Hge\UploadService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Uploads a filled-in Latin Honor Excel template. The school and year come
 * from the template itself, so only the file (and a duplicate confirmation) is sent.
 */
class HgeTemplateUploadRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.(UploadService::MAX_BYTES / 1024)],
            'confirm_duplicate' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.extensions' => 'Only Excel (.xlsx) files are accepted.',
            'file.max' => 'The file exceeds the maximum allowed size of 20 MB.',
        ];
    }
}
