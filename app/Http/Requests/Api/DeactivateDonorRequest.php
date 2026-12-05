<?php

namespace App\Http\Requests\Api;

use App\Services\Auth\CurrentPasswordCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * R2.1: leaving donor access asks for the current password, as the web's confirmation does, and its failed guesses
 * count with the web's (same action prefix).
 */
class DeactivateDonorRequest extends FormRequest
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
            'password' => ['required', 'string', 'max:255'],
            // The donor access version the app last read (`donor_access_version`); a mismatch is a conflict.
            'version' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('password')) {
                    return;
                }

                $reason = app(CurrentPasswordCheck::class)->failure($this->user(), $this->input('password'), 'donor-access-deactivation');

                if ($reason !== null) {
                    $validator->errors()->add('password', $reason);
                }
            },
        ];
    }
}
