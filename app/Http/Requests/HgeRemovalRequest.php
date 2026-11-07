<?php

namespace App\Http\Requests;

use App\Support\Hge\RecycleBin;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Removing a saved record needs a reason: plain text with at least one
 * letter, so "N/A" or "-" is refused. The reason goes to the recycle bin.
 */
class HgeRemovalRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500', fn (string $attribute, mixed $value, \Closure $fail) => RecycleBin::isValidReason((string) $value)
                ? null
                : $fail('The reason must be plain text (letters and numbers only), not "N/A", "-" or other special characters.')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['reason.required' => 'Please provide a reason for the removal.'];
    }
}
