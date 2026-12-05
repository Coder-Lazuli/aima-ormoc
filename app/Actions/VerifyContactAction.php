<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Services\AuditService;
use App\Services\Otp\ContactOtpService;
use App\Services\Otp\OtpSender;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R1.22: verify a person's own unverified contact. A code goes to the contact itself and
 * the person reads it out; staff never see it, so the contact is proven the same way as in
 * registration (R1.3), only with staff driving. A contact is held by one person at a time, so
 * there is no competing claim to settle here.
 */
class VerifyContactAction
{
    /** How long a verified code stays good for the submit. */
    public const PROOF_MINUTES = 15;

    public function __construct(
        private readonly ContactOtpService $otp,
        private readonly OtpSender $sender,
        private readonly AuditService $audits,
    ) {}

    /** When the code already sent to the contact expires, or null when none is live. */
    public function liveCodeExpiry(?Contact $contact): ?CarbonInterface
    {
        $expiry = $contact?->claim_otp_expiry;

        return $expiry !== null && $expiry->isFuture() ? $expiry : null;
    }

    /**
     * Send the code to the contact. The resend cooldown and the staff member's own hourly
     * limit apply.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function sendCode(User $user, Contact $contact, User $actor): void
    {
        $this->assertAllowed($user, $actor);
        $contact = $this->ownUnverified($user, $contact);

        $this->otp->issueAndSend($contact, $this->sender, $actor->id);
    }

    /**
     * Check the typed code without verifying anything, so the form can say where the actor
     * is that it is wrong or expired. A wrong code still counts against the attempt cap.
     *
     * @return array{contact_id: int, claimed_at: string, verified_at: string}
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function checkCode(User $user, Contact $contact, string $code, User $actor): array
    {
        $this->assertAllowed($user, $actor);
        $contact = $this->ownUnverified($user, $contact);

        if ($this->otp->verify($contact, $code) === false) {
            throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
        }

        return [
            'contact_id' => $contact->id,
            'claimed_at' => (string) $contact->user_claimed_at?->toIso8601String(),
            'verified_at' => now()->toIso8601String(),
        ];
    }

    /**
     * A proof counts only while it is recent and for this contact and the claim it was made against.
     *
     * @param  array{contact_id?: int, claimed_at?: string, verified_at?: string}|null  $proof
     */
    public function proofIsValid(?array $proof, ?Contact $contact): bool
    {
        return $proof !== null
            && $contact !== null
            && (int) ($proof['contact_id'] ?? 0) === $contact->id
            && ($proof['claimed_at'] ?? null) === (string) $contact->user_claimed_at?->toIso8601String()
            && Carbon::parse($proof['verified_at'] ?? '2000-01-01')->greaterThan(now()->subMinutes(self::PROOF_MINUTES));
    }

    /**
     * Mark the contact verified, on a code verified earlier ($proof) or one typed now ($code).
     *
     * @param  array{contact_id?: int, claimed_at?: string, verified_at?: string}|null  $proof
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function handle(User $user, Contact $contact, User $actor, ?string $actorRole = null, ?string $code = null, ?array $proof = null): Contact
    {
        $this->assertAllowed($user, $actor);

        // The code is checked before the transaction, so a wrong one still counts against the
        // attempt cap instead of being rolled back with the rest.
        $contact = $this->ownUnverified($user, $contact->fresh() ?? $contact);

        if (! $this->proofIsValid($proof, $contact)) {
            if (blank($code)) {
                throw ValidationException::withMessages(['code' => 'Send a code to the contact and enter it here.']);
            }

            if ($this->otp->verify($contact, (string) $code) === false) {
                throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
            }
        }

        return DB::transaction(function () use ($user, $contact, $actor, $actorRole): Contact {
            $contact = $this->ownUnverified($user, Contact::query()->lockForUpdate()->findOrFail($contact->getKey()));

            $contact->update([
                'verified_at' => now(),
                'claim_otp' => null,
                'claim_otp_expiry' => null,
                'otp_resend_count' => 0,
                'failed_attempts' => 0,
            ]);

            $this->audits->record(
                code: 'CONTACT_VERIFIED',
                subjectType: 'users',
                subjectId: $user->id,
                description: "Verified {$contact->kind->value} contact {$contact->contact} with a code",
                details: ['contact_id' => $contact->id, 'kind' => $contact->kind->value, 'by_staff' => true],
                actor: $actor,
                actorRole: $actorRole,
            );

            return $contact;
        });
    }

    private function assertAllowed(User $user, User $actor): void
    {
        if (! app(ManageableAccounts::class)->canManage($actor, $user)) {
            throw new AuthorizationException('You are not allowed to change this person\'s contacts.');
        }
    }

    private function ownUnverified(User $user, Contact $contact): Contact
    {
        if ((int) $contact->claiming_user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['contact' => 'That contact does not belong to this person.']);
        }

        if ($contact->verified_at !== null) {
            throw ValidationException::withMessages(['contact' => 'That contact is already verified.']);
        }

        return $contact;
    }
}
