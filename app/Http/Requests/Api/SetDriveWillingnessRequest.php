<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * R5.3-EX14: the state the donor wants, willing or not. Asking for the state they already have changes nothing, so a
 * double tap cannot undo itself the way a toggle would.
 */
class SetDriveWillingnessRequest extends FormRequest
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
            'willing' => ['required', 'boolean'],
        ];
    }
}
