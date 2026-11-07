<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A CSV upload for an import. Access is checked by the route's module gate.
 */
class ImportCsvRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'csv_file' => ['required', 'file', 'extensions:csv', 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'csv_file.extensions' => 'Only .csv files are accepted.',
            'csv_file.mimetypes' => 'That file is not a CSV.',
            'csv_file.max' => 'The file exceeds the 5 MB limit.',
        ];
    }
}
