<?php

namespace App\Http\Requests\Api;

use App\Services\Donors\DonorNotificationChoices;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * R6.4: a break of the length the donor chose: a whole number and a unit (days, weeks or months). The type is checked here;
 * the rules about length (at least 1, up to a year) are the service's, so the donor panel and the API cannot differ.
 */
class StartNotificationBreakRequest extends FormRequest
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
            'amount' => ['required', 'integer'],
            'unit' => ['required', 'string', Rule::in(array_keys(DonorNotificationChoices::BREAK_UNITS))],
        ];
    }
}
