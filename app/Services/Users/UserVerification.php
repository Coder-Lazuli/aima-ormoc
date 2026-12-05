<?php

namespace App\Services\Users;

use App\Enums\UserStatus;
use App\Models\Contact;
use App\Models\User;

/**
 * R1.21: a person is verified when they hold at least one verified contact. The stored
 * `users.status` (and `verified_at`) only mirrors that, and is recalculated here, from
 * Contact's model events, whenever a contact's verification or owner changes: so there is
 * no other place that sets it, and no way for it to drift.
 */
class UserVerification
{
    public function sync(?int $userId): void
    {
        $user = $userId === null ? null : User::query()->find($userId);

        if ($user === null) {
            return;
        }

        $verified = Contact::query()
            ->where('claiming_user_id', $user->getKey())
            ->whereNotNull('verified_at')
            ->exists();

        $status = $verified ? UserStatus::Verified : UserStatus::Unverified;
        $verifiedAt = $verified ? ($user->verified_at ?? now()) : null;

        if ($user->status === $status && ($user->verified_at === null) === ($verifiedAt === null)) {
            return;
        }

        $user->forceFill(['status' => $status->value, 'verified_at' => $verifiedAt])->save();
    }
}
