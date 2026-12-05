<?php

namespace App\Http\Resources\Api;

use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the donor's own contacts (R1.11), as the web's account page lists it. The controller sets `can_remove` from the
 * same guard the removal uses, so the app can disable Remove with the reason instead of failing afterwards.
 *
 * @mixin Contact
 */
class ContactResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** @var string The email address or phone number. */
            'contact' => $this->contact,
            /** `EMAIL` or `PHONE_NUMBER`. */
            'kind' => $this->kind->value,
            /** True once the donor has proved the contact is theirs. */
            'verified' => $this->verified_at !== null,
            /** True when operational notices are sent to this contact. */
            'notify' => (bool) $this->notify,
            /** False for the donor's last verified contact, which cannot be removed. */
            'can_remove' => (bool) $this->can_remove,
        ];
    }
}
