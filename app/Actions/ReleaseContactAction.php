<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\Contact;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R1.12: revoke a claimed contact so it can be claimed again (the audit code stays
 * CONTACT_RELEASED), verified or not, by an app admin only; staff replace unverified contacts
 * instead (R1.19). Nobody is told about an unverified one, since nothing about it was ever proven. No replacement is asked for: when it was the person's last verified
 * contact they go back to UNVERIFIED, so the No contact queue (R1.5) shows they need a
 * contact, and one is added there.
 */
class ReleaseContactAction
{
    public function __construct(
        private readonly ContactRemovalGuard $guard,
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    /** The reasons that fit a contact: what was proven about it decides them. */
    public const VERIFIED_REASONS = ['recycled', 'dispute'];

    public const UNVERIFIED_REASONS = ['mistake', 'dispute'];

    /**
     * When `$actor` is given the revoke is authorized here: it needs an app admin.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function handle(Contact $contact, string $reason, ?User $actor = null): Contact
    {
        return DB::transaction(function () use ($contact, $reason, $actor): Contact {
            $contact->refresh();

            $user = $contact->user;
            $wasVerified = $contact->verified_at !== null;
            $leavesNoVerifiedContact = $wasVerified && $user !== null && $this->guard->leavesNoVerifiedContact($contact);

            if ($actor !== null && ! app(ManageableAccounts::class)->canRevokeContact($actor)) {
                throw new AuthorizationException('Only an app admin can revoke a contact.');
            }

            if ($actor !== null && $user !== null && app(ManageableAccounts::class)->isBlocked($user)) {
                throw new AuthorizationException('A blocked person cannot be changed.');
            }

            if (! in_array($reason, $wasVerified ? self::VERIFIED_REASONS : self::UNVERIFIED_REASONS, true)) {
                throw ValidationException::withMessages([
                    'reason' => 'The selected reason is invalid.',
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
                code: 'CONTACT_RELEASED',
                subjectType: 'users',
                subjectId: $user?->id,
                description: "Revoked contact {$contact->contact}".($user !== null ? " for {$user->name}" : ''),
                details: [
                    'contact_id' => $contact->id,
                    'reason' => $reason,
                    'left_unverified' => $leavesNoVerifiedContact,
                    'was_verified' => $wasVerified,
                ],
                actor: $actor,
            );

            if ($user !== null && $wasVerified) {
                $this->notifications->create(
                    code: 'CONTACT_RELEASED',
                    payload: [
                        'contact_id' => $contact->id,
                        'reason' => $reason,
                    ],
                    recipients: [new NotificationRecipient($user, AccountRole::All)],
                );
            }

            return $contact;
        });
    }
}
