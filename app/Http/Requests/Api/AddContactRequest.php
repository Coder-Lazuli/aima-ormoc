<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * R1.23: the six-digit code that was sent to the contact. The contact itself is not sent again: the server kept the one
 * the code was sent for, so a code cannot be used for another contact.
 */
class AddContactRequest extends FormRequest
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
            /** The six digits sent to the contact. */
            'code' => ['required', 'digits:6'],
        ];
    }
}
