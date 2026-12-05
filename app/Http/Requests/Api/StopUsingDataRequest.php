<?php

namespace App\Http\Requests\Api;

use App\Services\Auth\CurrentPasswordCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * R2.11: the current password, to prove it is the person at the keyboard before their profile is blocked. Wrong guesses
 * are counted per person, five a minute, with the same key as the donor panel's confirmation (`self-block`), so the web
 * and the app count together.
 */
class StopUsingDataRequest extends FormRequest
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
            'password' => ['required', 'string', 'max:255'],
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

                $reason = app(CurrentPasswordCheck::class)->failure($this->user(), $this->input('password'), 'self-block');

                if ($reason !== null) {
                    $validator->errors()->add('password', $reason);
                }
            },
        ];
    }
}
