<?php

namespace App\Actions;

use App\Enums\ContactAvailability;
use App\Enums\ContactConflictMethod;
use App\Enums\ContactKind;
use App\Models\Contact;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AuditService;
use App\Support\ContactNormalizer;
use App\Support\RevokedContacts;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R1.19: replace a person's unverified contact, usually a typo at registration.
 *
 * Only an unverified contact can be replaced; releasing a verified one is an app
 * admin's job (R1.12). The new contact follows the registration rules (R1.2, R1.4):
 * verified elsewhere is blocked, a claim older than 24 hours is overridden, and a
 * fresher one is settled with a code sent to the contact itself, which this sends
 * through sendCode() when the actor asks, and verifies on the replace. Removing the old claim and making the
 * new one is one change. While there is no password yet, the new contact is sent a
 * fresh password reset link, and the old contact's links stop working because a link
 * only works while its contact is still claimed by the user.
 */
class ReplaceContactAction
{
    public function __construct(
        private readonly ContactConflictResolver $resolver,
        private readonly AccountLinkService $links,
        private readonly AuditService $audits,
        private readonly RegisterAccountAction $registration,
    ) {}

    /**
     * How a typed new contact is currently held: Stale (replaced without a code), Otp (a code
     * sent to it is needed), or null when nobody holds an unsettled claim on it.
     */
    public function conflictFor(string $input): ?ContactConflictMethod
    {
        $parsed = ContactNormalizer::parse($input);
        $existing = $parsed === null ? null : Contact::byValue($parsed['value'])->first();

        if ($existing === null || $this->registration->contactAvailability($parsed['value']) !== ContactAvailability::UnverifiedConflict) {
            return null;
        }

        return $this->resolver->availableMethods($existing)[0] ?? null;
    }

    /** When the code already sent to the typed contact expires, or null when none is live. */
    public function liveCodeExpiry(string $input): ?CarbonInterface
    {
        $parsed = ContactNormalizer::parse($input);
        $expiry = $parsed === null ? null : Contact::byValue($parsed['value'])->first()?->claim_otp_expiry;

        return $expiry !== null && $expiry->isFuture() ? $expiry : null;
    }

    /** A short availability note under the input, as in the registration wizard. */
    public function availabilityHint(string $input): ?string
    {
        $parsed = ContactNormalizer::parse($input);

        if ($parsed === null) {
            return null;
        }

        return match ($this->registration->contactAvailability($parsed['value'])) {
            ContactAvailability::Available => 'Available — this contact can be claimed.',
            ContactAvailability::VerifiedElsewhere => 'Blocked — already verified to another account.',
            ContactAvailability::UnverifiedConflict => $this->conflictFor($input) === ContactConflictMethod::Stale
                ? 'An older unverified claim by another account will be replaced.'
                : 'Another account claimed this recently; a code is needed.',
        };
    }

    /**
     * Send the code to the typed contact so a fresh claim on it can be settled. The resend
     * cooldown and the staff member's own hourly limit apply.
     *
     * @throws ValidationException
     */
    public function sendCode(string $input, User $actor): void
    {
        $parsed = ContactNormalizer::parse($input)
            ?? throw ValidationException::withMessages(['new_contact' => 'Enter a valid email address or Philippine mobile number.']);

        $existing = Contact::byValue($parsed['value'])->first();

        if ($existing === null || $this->conflictFor($input) !== ContactConflictMethod::Otp) {
            throw ValidationException::withMessages(['new_contact' => 'No code is needed for this contact.']);
        }

        $this->resolver->issueOtp($existing, $actor);
    }

    /** How long a verified code stays good for the replacement. */
    public const PROOF_MINUTES = 15;

    /**
     * Check the code typed for a fresh claim without replacing anything, so the form can
     * report a wrong or expired code where the actor is. Returns a proof to hand back to
     * handle(). A wrong code still counts against the code's failed-attempt cap.
     *
     * @return array{contact: string, claimant: int, claimed_at: string, verified_at: string}
     *
     * @throws ValidationException
     */
    public function checkCode(string $input, string $code): array
    {
        $parsed = ContactNormalizer::parse($input)
            ?? throw ValidationException::withMessages(['new_contact' => 'Enter a valid email address or Philippine mobile number.']);

        $existing = Contact::byValue($parsed['value'])->first();

        if ($existing === null || $this->conflictFor($input) !== ContactConflictMethod::Otp) {
            throw ValidationException::withMessages(['new_contact' => 'No code is needed for this contact.']);
        }

        $this->resolver->checkOtp($existing, $code);

        return [
            'contact' => $parsed['value'],
            'claimant' => (int) $existing->claiming_user_id,
            'claimed_at' => (string) $existing->user_claimed_at?->toIso8601String(),
            'verified_at' => now()->toIso8601String(),
        ];
    }

    /**
     * A proof counts only while it is recent, for the contact typed now, and for the claim it
     * was made against (same holder, same claim time).
     *
     * @param  array{contact?: string, claimant?: int, claimed_at?: string, verified_at?: string}|null  $proof
     */
    public function proofIsValid(?array $proof, string $input): bool
    {
        $parsed = ContactNormalizer::parse($input);
        $existing = $parsed === null ? null : Contact::byValue($parsed['value'])->first();

        return $proof !== null
            && $existing !== null
            && ($proof['contact'] ?? null) === $parsed['value']
            && Carbon::parse($proof['verified_at'] ?? '2000-01-01')->greaterThan(now()->subMinutes(self::PROOF_MINUTES))
            && (int) ($proof['claimant'] ?? 0) === (int) $existing->claiming_user_id
            && ($proof['claimed_at'] ?? null) === (string) $existing->user_claimed_at?->toIso8601String();
    }

    /**
     * R1.20: give a person another contact, without replacing one. The same rules and the same
     * code step as replacing apply.
     *
     * @param  array{contact?: string, claimant?: int, claimed_at?: string, verified_at?: string}|null  $proof
     * @return array{replaced: bool, link_sent: bool, by_code: bool, contact: Contact|null}
     */
    public function add(User $user, string $input, User $actor, ?string $actorRole = null, ?string $code = null, ?array $proof = null): array
    {
        return $this->handle($user, null, $input, $actor, $actorRole, $code, $proof);
    }

    /**
     * @param  array{contact?: string, claimant?: int, claimed_at?: string, verified_at?: string}|null  $proof  from checkCode()
     * @return array{replaced: bool, link_sent: bool, by_code: bool, contact: Contact|null}
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function handle(User $user, ?Contact $old, string $input, User $actor, ?string $actorRole = null, ?string $code = null, ?array $proof = null): array
    {
        if (! app(ManageableAccounts::class)->canManage($actor, $user)) {
            throw new AuthorizationException('You are not allowed to change this person\'s contacts.');
        }

        // A code typed now is checked before the transaction, so a wrong one still counts against
        // the code's attempt cap instead of being rolled back with the rest.
        $codeChecked = false;

        if (filled($code) && ! $this->proofIsValid($proof, $input) && $this->conflictFor($input) === ContactConflictMethod::Otp) {
            $this->resolver->checkOtp(Contact::byValue(ContactNormalizer::parse($input)['value'])->firstOrFail(), (string) $code);
            $codeChecked = true;
        }

        $result = DB::transaction(function () use ($user, $old, $input, $actor, $actorRole, $codeChecked, $proof): array {
            // Adding has no contact to replace.
            if ($old !== null) {
                $old = Contact::query()->lockForUpdate()->findOrFail($old->getKey());

                if ((int) $old->claiming_user_id !== (int) $user->id) {
                    throw ValidationException::withMessages(['contact' => 'That contact does not belong to this person.']);
                }

                if ($old->verified_at !== null) {
                    throw ValidationException::withMessages(['contact' => 'A verified contact can only be revoked by an app admin.']);
                }
            }

            $parsed = ContactNormalizer::parse($input)
                ?? throw ValidationException::withMessages(['new_contact' => 'Enter a valid email address or Philippine mobile number.']);

            if ($old !== null && $parsed['value'] === $old->contact) {
                throw ValidationException::withMessages(['new_contact' => 'That is the contact being replaced.']);
            }

            // One that was revoked from this person goes back only through an app admin.
            if (RevokedContacts::wasRevokedFrom($parsed['value'], $user) && ! app(ManageableAccounts::class)->canRevokeContact($actor)) {
                throw ValidationException::withMessages(['new_contact' => RevokedContacts::message()]);
            }

            $existing = Contact::byValue($parsed['value'])->first();

            if ($existing !== null && (int) $existing->claiming_user_id === (int) $user->id) {
                throw ValidationException::withMessages(['new_contact' => 'That is already one of this person\'s contacts.']);
            }

            $availability = $this->registration->contactAvailability($parsed['value']);

            if ($availability === ContactAvailability::VerifiedElsewhere) {
                throw ValidationException::withMessages(['new_contact' => 'That contact is verified to another account, so it cannot be claimed.']);
            }

            $proven = false;

            if ($availability === ContactAvailability::UnverifiedConflict) {
                $method = $this->resolver->availableMethods($existing)[0] ?? null;

                if ($method === ContactConflictMethod::Otp) {
                    if ($codeChecked || $this->proofIsValid($proof, $input)) {
                        $this->resolver->overrideProven($existing, $actor, $actorRole);
                    } else {
                        throw ValidationException::withMessages(['new_contact' => 'Another account claimed this contact less than 24 hours ago. Send a code to it and enter it here.']);
                    }

                    $proven = true;
                } else {
                    $this->resolver->overrideStale($existing, $actor, $actorRole);
                }
            }

            if ($old !== null) {
                $this->unclaim($old, $user, $actor, $actorRole);
            }
            $new = $this->claim($parsed['value'], $parsed['kind']->value, $existing, $user, $actor, $actorRole);

            // The code proved the person controls it, so it is verified at once, as in registration (R1.4).
            if ($proven) {
                $this->registration->adoptVerifiedContact($new, $user);
            }

            return ['replaced' => true, 'link_sent' => false, 'by_code' => false, 'contact' => $new];
        });

        if ($result['replaced'] && $user->activation_pending && ($old !== null || $user->contacts()->count() === 1)) {
            if ($result['contact']->kind === ContactKind::PhoneNumber) {
                // A mobile number is sent no link, and no code unless the person asks for it on Forgot password (R1.9).
                $result['by_code'] = true;
            } else {
                try {
                    $this->links->send($user, $result['contact'], $actor);
                    $result['link_sent'] = true;
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        return $result;
    }

    private function unclaim(Contact $old, User $user, User $actor, ?string $actorRole): void
    {
        $old->update([
            'claiming_user_id' => null,
            'user_claimed_at' => null,
            'verified_at' => null,
            'claim_otp' => null,
            'claim_otp_expiry' => null,
            'otp_resend_count' => 0,
            'failed_attempts' => 0,
        ]);

        $this->audits->record(
            code: 'CONTACT_UNCLAIMED',
            subjectType: 'users',
            subjectId: $user->id,
            description: "Replaced {$old->kind->value} contact {$old->contact}",
            details: ['contact_id' => $old->id, 'kind' => $old->kind->value, 'reason' => 'replaced'],
            actor: $actor,
            actorRole: $actorRole,
        );
    }

    private function claim(string $value, string $kind, ?Contact $existing, User $user, User $actor, ?string $actorRole): Contact
    {
        $existing = $existing?->fresh();

        if ($existing !== null) {
            $existing->update(['claiming_user_id' => $user->id, 'user_claimed_at' => now()]);
            $contact = $existing;
        } else {
            $contact = Contact::create([
                'contact' => $value,
                'kind' => $kind,
                'claiming_user_id' => $user->id,
                'user_claimed_at' => now(),
                'created_at' => now(),
            ]);
        }

        $this->audits->record(
            code: 'CONTACT_CLAIMED',
            subjectType: 'users',
            subjectId: $user->id,
            description: "Claimed {$kind} contact {$value} as a replacement",
            details: ['contact_id' => $contact->id, 'kind' => $kind],
            actor: $actor,
            actorRole: $actorRole,
        );

        return $contact;
    }
}
