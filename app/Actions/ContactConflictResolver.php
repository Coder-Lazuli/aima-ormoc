<?php

namespace App\Actions;

use App\Enums\ContactConflictMethod;
use App\Models\Contact;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Otp\ContactOtpService;
use App\Services\Otp\OtpSender;
use Illuminate\Validation\ValidationException;

/**
 * R1.4 contact-conflict resolution. A claim is stale when it is older than
 * 24h and is overridden directly. A fresh claim is settled the way any
 * contact is proven: a one-time code goes to the contested contact itself, and
 * whoever enters it correctly supersedes the prior unverified claim. Both
 * clear the competing claim so the contact becomes claimable again and record
 * the CONTACT_OVERRIDE_* audit against the displaced claimant; the stale/fresh
 * label only says why the prior claim fell away.
 */
class ContactConflictResolver
{
    public const STALE_AFTER_HOURS = 24;

    public function __construct(
        private ContactOtpService $otpService,
        private OtpSender $otpSender,
        private AuditService $audit,
    ) {}

    public function isConflict(Contact $contact): bool
    {
        return $contact->claiming_user_id !== null && $contact->verified_at === null;
    }

    public function isStale(Contact $contact): bool
    {
        $claimedAt = $contact->user_claimed_at;

        return $this->isConflict($contact)
            && $claimedAt !== null
            && $claimedAt->lte(now()->subHours(self::STALE_AFTER_HOURS));
    }

    /**
     * The resolution path for a contact, used to drive the wizard: a stale
     * claim is overridden, a fresh one needs the one-time code.
     *
     * @return list<ContactConflictMethod>
     */
    public function availableMethods(Contact $contact): array
    {
        if (! $this->isConflict($contact)) {
            return [];
        }

        return $this->isStale($contact)
            ? [ContactConflictMethod::Stale]
            : [ContactConflictMethod::Otp];
    }

    /**
     * Release a stale competing claim so the contact can be claimed again.
     *
     * @throws ValidationException
     */
    public function overrideStale(Contact $contact, ?User $actor = null, ?string $actorRole = null): Contact
    {
        $this->assertResolvable($contact);

        if (! $this->isStale($contact)) {
            throw ValidationException::withMessages([
                'contact' => 'This claim is still fresh. A one-time code sent to the contact is needed instead of a staleness override.',
            ]);
        }

        $this->releaseCompetingClaim($contact, ContactConflictMethod::Stale, $actor, $actorRole);

        return $contact;
    }

    /**
     * Send a one-time code to the contested contact itself, through the
     * standard OTP service: the resend cooldown applies, and the hourly limit is
     * the staff member's own (ContactOtpService::MAX_STAFF_ISSUES_PER_HOUR).
     *
     * @throws ValidationException
     */
    public function issueOtp(Contact $contact, ?User $actor = null): Contact
    {
        $this->assertResolvable($contact);

        if ($this->isStale($contact)) {
            throw ValidationException::withMessages([
                'contact' => 'This claim is stale. Override it directly instead of sending a code.',
            ]);
        }

        // Staff-sent codes use the staff's own allowance, so a flood of self-service
        // requests for this contact cannot lock staff out of settling the conflict.
        $this->otpService->issueAndSend($contact, $this->otpSender, $actor?->id);

        return $contact;
    }

    /**
     * Check the code sent to the contact WITHOUT releasing the claim, so the
     * wizard can verify it early (and report a wrong or expired code where the
     * actor is) while the override itself waits until the account is created.
     * A wrong code still counts against the code's failed-attempt cap.
     *
     * @throws ValidationException
     */
    public function checkOtp(Contact $contact, string $code): void
    {
        $this->assertResolvable($contact);

        if ($this->isStale($contact)) {
            throw ValidationException::withMessages([
                'otp' => 'This claim is stale. Override it directly instead of entering a code.',
            ]);
        }

        if ($this->otpService->verify($contact, $code) === false) {
            throw ValidationException::withMessages([
                'otp' => 'The code is incorrect.',
            ]);
        }
    }

    /**
     * Settle a fresh claim when the code sent to the contact is entered
     * correctly: check it, then release the prior claim.
     *
     * @throws ValidationException
     */
    public function verifyOtp(Contact $contact, string $code, ?User $actor = null, ?string $actorRole = null): Contact
    {
        $this->checkOtp($contact, $code);

        return $this->overrideProven($contact, $actor, $actorRole);
    }

    /**
     * Release a fresh claim whose code was already verified earlier (see
     * checkOtp). The caller is responsible for the proof still being valid: recent
     * enough, and for the same claim.
     *
     * @throws ValidationException
     */
    public function overrideProven(Contact $contact, ?User $actor = null, ?string $actorRole = null): Contact
    {
        $this->assertResolvable($contact);

        $this->releaseCompetingClaim($contact, ContactConflictMethod::Otp, $actor, $actorRole);

        return $contact;
    }

    private function assertResolvable(Contact $contact): void
    {
        if (! $this->isConflict($contact)) {
            throw ValidationException::withMessages([
                'contact' => 'This contact has no unsettled claim to override.',
            ]);
        }
    }

    private function releaseCompetingClaim(
        Contact $contact,
        ContactConflictMethod $method,
        ?User $actor,
        ?string $actorRole,
    ): void {
        $oldClaimant = $contact->user;
        $contact->update([
            'claim_otp' => null,
            'claim_otp_expiry' => null,
            'claiming_user_id' => null,
            'user_claimed_at' => null,
            'verified_at' => null,
            'otp_resend_count' => 0,
            'failed_attempts' => 0,
        ]);

        $this->audit->record(
            code: match ($method) {
                ContactConflictMethod::Stale => 'CONTACT_OVERRIDE_STALE',
                ContactConflictMethod::Otp => 'CONTACT_OVERRIDE_OTP',
            },
            subjectType: 'users',
            subjectId: $oldClaimant?->id,
            description: sprintf(
                'Overrode the %s claim on %s held by %s via %s',
                $contact->kind->value,
                $contact->contact,
                $oldClaimant?->name ?? 'the previous claimant',
                $method->getLabel(),
            ),
            details: ['contact_id' => $contact->id, 'method' => $method->value],
            actor: $actor,
            actorRole: $actorRole,
        );
    }
}
