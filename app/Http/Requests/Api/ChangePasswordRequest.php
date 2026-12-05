<?php

namespace App\Http\Requests\Api;

use App\Services\Auth\CurrentPasswordCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/**
 * R1.8: a new password, with the current one to prove it is the person at the keyboard. The rule for a new password is
 * the system's own (`Password::defaults()`, the same one the web's password pages use), and a new password must differ
 * from the current one. Wrong guesses of the current password are counted per person, five a minute.
 */
class ChangePasswordRequest extends FormRequest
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
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255', Password::defaults(), 'confirmed', 'different:current_password'],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('current_password')) {
                    return;
                }

                $reason = app(CurrentPasswordCheck::class)->failure($this->user(), $this->input('current_password'), 'password-change');

                if ($reason !== null) {
                    $validator->errors()->add('current_password', $reason);
                }
            },
        ];
    }
}
