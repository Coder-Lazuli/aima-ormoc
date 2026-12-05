<?php

namespace App\Http\Requests\Api;

use App\Actions\ReportLiveLocationAction;
use Illuminate\Foundation\Http\FormRequest;

class ReportLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The donor panel's own position rules (R2.4): inside the Philippines, as numbers.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ReportLiveLocationAction::rules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ReportLiveLocationAction::messages();
    }
}
