<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * R6.1-EX3 - "a recipient can turn off contact-channel delivery for their own contacts at any time".
 *
 * `contacts.notify` is the gate on contact-channel delivery of operational notices
 * (`NotificationService::deliverableContacts`); security notices ignore it (B73). Turning delivery off, or on, is the
 * whole effect: the requirement names no audit event and no notification, so neither is invented.
 */
class SetContactNotifyAction
{
    /**
     * @throws ValidationException when the contact is not claimed by this user
     */
    public function handle(User $user, Contact $contact, bool $notify): Contact
    {
        if ($contact->claiming_user_id !== $user->id) {
            throw ValidationException::withMessages([
                'contact' => 'You can only change delivery for a contact claimed by your own account.',
            ]);
        }

        $contact->update(['notify' => $notify]);

        return $contact;
    }
}
