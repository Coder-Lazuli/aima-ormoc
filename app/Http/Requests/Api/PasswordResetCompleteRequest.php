<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * R1.9: the proof that the code was right, the new password (the system's own rule, as every password page applies it)
 * and the device the donor is on, which is trusted when the password is set (R1.13). The password is checked here,
 * before the code is touched, so a weak one does not use the code up.
 */
class PasswordResetCompleteRequest extends FormRequest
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
            'proof' => ['required', 'string', 'max:2000'],
            'password' => ['required', 'string', 'max:255', Password::defaults(), 'confirmed'],
            'device_id' => ['required', 'uuid'],
        ];
    }
}
