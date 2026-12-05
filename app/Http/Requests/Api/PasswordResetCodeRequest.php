<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * R1.9: the mobile number and the 6-digit code texted to it. A code is read with the spaces a person may type in it
 * ("482 913"), as the web's page does.
 */
class PasswordResetCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => preg_replace('/\D/', '', (string) $this->input('code'))]);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'max:255'],
            'code' => ['required', 'digits:6'],
        ];
    }
}
