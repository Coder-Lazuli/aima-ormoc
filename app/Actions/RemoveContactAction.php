<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\Contact;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R1.11 — self-service contact removal. The signed-in user drops their own
 * claim on a contact; the row itself survives and becomes claimable again.
 *
 * Exceptions:
 * - Cannot remove the account's last verified contact — no self-service
 *   override (a replacement is an admin action, R1.12).
 * - Only a contact actually claimed by the acting user can be removed.
 */
class RemoveContactAction
{
    public function __construct(
        private readonly ContactRemovalGuard $guard,
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $user, Contact $contact): Contact
    {
        return DB::transaction(function () use ($user, $contact): Contact {
            $contact->refresh();

            if ($contact->claiming_user_id !== $user->id) {
                throw ValidationException::withMessages([
                    'contact' => 'You can only remove a contact claimed by your own account.',
                ]);
            }

            if ($this->guard->leavesNoVerifiedContact($contact)) {
                throw ValidationException::withMessages([
                    'contact' => 'You cannot remove your last verified contact. Ask an administrator to release it with a replacement.',
                ]);
            }

            $contact->update([
                'claim_otp' => null,
                'claim_otp_expiry' => null,
                'claiming_user_id' => null,
                'user_claimed_at' => null,
                'verified_at' => null,
                'otp_resend_count' => 0,
                'failed_attempts' => 0,
            ]);

            $this->audits->record(
                code: 'CONTACT_UNCLAIMED',
                subjectType: 'users',
                subjectId: $user->id,
                description: "Removed own contact {$contact->contact}",
                details: [
                    'contact_id' => $contact->id,
                    'kind' => $contact->kind instanceof \BackedEnum ? $contact->kind->value : $contact->kind,
                ],
                actor: $user,
            );

            $this->notifications->create(
                code: 'CONTACT_UNCLAIMED',
                payload: [
                    'contact_id' => $contact->id,
                    'kind' => $contact->kind instanceof \BackedEnum ? $contact->kind->value : $contact->kind,
                ],
                recipients: [new NotificationRecipient($user, AccountRole::All)],
            );

            return $contact;
        });
    }
}
