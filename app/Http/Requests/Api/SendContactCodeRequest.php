<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * R1.23: ask for a code to be sent to a contact the donor wants to add, or to one of their own that is not verified.
 * The current password is asked before anything is sent, so a stolen session cannot add a way in.
 */
class SendContactCodeRequest extends FormRequest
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
            /** An email address or a Philippine mobile number. */
            'contact' => ['required', 'string', 'max:255'],
            /** The donor's current password. */
            'password' => ['required', 'string'],
        ];
    }
}
