<?php

namespace App\Support;

use App\Models\Audit;
use App\Models\Contact;
use App\Models\User;

/**
 * R1.20: whether a contact was once revoked from a person (R1.12). Staff may add or
 * replace with any other contact, but putting a revoked one back is an app admin's call,
 * since someone decided it should go.
 */
class RevokedContacts
{
    public static function wasRevokedFrom(string $canonicalContact, User $user): bool
    {
        $contactId = Contact::byValue($canonicalContact)->value('id');

        if ($contactId === null) {
            return false;
        }

        return Audit::query()
            ->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_RELEASED'))
            ->where('subject_type', 'users')
            ->where('subject_id', $user->id)
            ->where('details->contact_id', $contactId)
            ->exists();
    }

    public static function message(): string
    {
        return 'This contact was revoked from this person. Only an app admin can add it back.';
    }
}
