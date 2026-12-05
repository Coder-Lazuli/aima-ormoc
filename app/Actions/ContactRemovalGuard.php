<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Shared R1.11/R1.12 guard: does removing this contact leave its claiming
 * user without any verified contact? Both the self-service removal (R1.11)
 * and the admin release (R1.12) must refuse to do that.
 */
class ContactRemovalGuard
{
    /**
     * Whether removing this contact would leave the claiming user with zero
     * verified contacts. Optionally accepts an already-loaded collection of
     * contacts to avoid a redundant query.
     */
    public function leavesNoVerifiedContact(Contact $contact, ?Collection $existingContacts = null): bool
    {
        $user = $contact->user;

        if ($user === null || $contact->verified_at === null) {
            return false;
        }

        return $this->verifiedContactCount($user, $existingContacts) === 1;
    }

    /**
     * Count the user's verified contacts. Optionally uses a pre-loaded
     * collection instead of querying the database.
     */
    public function verifiedContactCount(User $user, ?Collection $existingContacts = null): int
    {
        if ($existingContacts !== null) {
            return $existingContacts->whereNotNull('verified_at')->count();
        }

        return $user->contacts()->whereNotNull('verified_at')->count();
    }
}
