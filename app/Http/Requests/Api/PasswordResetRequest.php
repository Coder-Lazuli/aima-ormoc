<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * R1.9: who is asking for a link to set a new password: the email address or phone number of the account.
 */
class PasswordResetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'max:255'],
        ];
    }
}
