<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class VerifyLoginRequest extends FormRequest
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
            'temp_token' => ['required', 'string', 'max:128'],
            'code' => ['required', 'digits:6'],
            'device_id' => ['required', 'uuid'],
        ];
    }
}
