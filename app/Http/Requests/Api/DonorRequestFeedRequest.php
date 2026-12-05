<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class DonorRequestFeedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The donor panel's feed pages by number and offers no search or filters (B120), so the API takes the page only.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
