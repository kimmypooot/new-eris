<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The official receipt that confirms an examinee's slot.
 */
class ComexReceiptRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'or_no' => ['required', 'string', 'max:64'],
            'or_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
