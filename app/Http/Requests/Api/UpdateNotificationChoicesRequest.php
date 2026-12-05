<?php

namespace App\Http\Requests\Api;

use App\Enums\DonorNotificationGroup;
use Illuminate\Foundation\Http\FormRequest;

/**
 * R6.4: switch groups of operational notices on or off. Only the groups the system has can be named; one not named is
 * left as it was.
 */
class UpdateNotificationChoicesRequest extends FormRequest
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
        $groups = array_map(fn (DonorNotificationGroup $group): string => $group->value, DonorNotificationGroup::cases());

        return [
            'groups' => ['required', 'array:'.implode(',', $groups)],
            'groups.*' => ['boolean'],
        ];
    }
}
