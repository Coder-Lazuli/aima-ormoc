<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * R6.1-EX3: turn contact-channel delivery of operational notices on or off for one of the donor's own contacts.
 */
class UpdateContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'notify' => ['required', 'boolean'],
        ];
    }
}
