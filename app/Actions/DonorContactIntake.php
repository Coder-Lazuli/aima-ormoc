<?php

namespace App\Actions;

use App\Enums\ContactKind;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Models\Profile;
use App\Models\User;
use App\Services\AuditService;
use App\Support\ActorRole;
use App\Support\ContactNormalizer;
use App\Support\DonationIntakeSteps;
use Illuminate\Validation\ValidationException;

/**
 * R4.5: the contacts staff are given for a donor at intake. Shared by every way
 * a donor is added, so they follow one rule.
 *
 * A claim by a donor is only a claim. It takes nothing from anyone: a user or
 * another donor may hold the same contact unverified, and both stand. The one
 * refusal is a contact that is verified, because someone has proven it is
 * theirs (R1.2). A contact the person's own account already holds is not
 * claimed again.
 *
 * A contact is required when nothing on file can reach the person
 * (DonationIntakeSteps::contactNeeded()); someone already reachable needs none. A donor with no
 * account answers for every contact their record claims, each still correct or removed (R2.5),
 * and may give one of a kind they no longer hold. Claimed contacts are never verified and not
 * notified until a user claims them and completes R1.3.
 */
class DonorContactIntake
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * The contacts to claim, parsed and checked before anything is written.
     *
     * @param  array<string, mixed>  $data  `email` and `phone`
     * @return list<array{kind: ContactKind, value: string, display: string}>
     *
     * @throws ValidationException
     */
    public function parse(array $data, ?Profile $existing): array
    {
        $ownUserIds = $existing === null ? [] : $existing->users()->pluck('users.id')->all();
        $given = [];

        foreach (['email' => ContactKind::Email, 'phone' => ContactKind::PhoneNumber] as $field => $kind) {
            $input = trim((string) ($data[$field] ?? ''));

            if ($input === '') {
                continue;
            }

            $parsed = ContactNormalizer::parse($input);

            if ($parsed === null || $parsed['kind'] !== $kind) {
                throw ValidationException::withMessages([
                    $field => $kind === ContactKind::Email
                        ? 'Enter a valid email address.'
                        : 'Enter a valid Philippine mobile number.',
                ]);
            }

            $contact = Contact::query()->where('contact', $parsed['value'])->first();

            // The person's own account already holds this contact.
            if ($contact !== null && in_array($contact->claiming_user_id, $ownUserIds, true)) {
                continue;
            }

            // R1.2: only a verified contact is someone else's. An unverified claim, by a
            // user or a donor, does not stop another from claiming it.
            if ($contact !== null && $contact->verified_at !== null) {
                throw ValidationException::withMessages([
                    $field => 'This '.strtolower($kind->getLabel()).' is already verified to another account. Use a different one.',
                ]);
            }

            // A person with an account gets the contact on the account, so it is checked as
            // Create account checks one (R1.2): an unverified claim by another user is a conflict
            // to settle first, not something to claim over.
            if ($ownUserIds !== [] && $contact?->claiming_user_id !== null) {
                throw ValidationException::withMessages([
                    $field => 'This '.strtolower($kind->getLabel()).' has an unsettled claim by another account. Resolve the conflict before using it.',
                ]);
            }

            $given[] = $parsed;
        }

        return $given;
    }

    /**
     * Whether the person can still be reached once the contacts given are claimed and the
     * answers applied (R2.5). Nothing is written.
     *
     * A person with no account answers for each contact the donor record claims, `keep` or
     * `remove`, and the contacts that stay plus those given leave at most one email and one phone
     * number and at least one contact. Anyone else is asked for a contact only when nothing reaches them.
     *
     * @param  list<array{kind: ContactKind, value: string, display: string}>  $given  as parse() returned them
     * @param  array<int|string, mixed>  $answers  contact id => `keep` or `remove`
     *
     * @throws ValidationException
     */
    public function assertReachable(?Profile $existing, array $given, array $answers = []): void
    {
        $claims = DonationIntakeSteps::claimsToReconfirm($existing);
        $noContact = ValidationException::withMessages([
            'email' => 'Give an email address or a phone number, so the donor can be reached.',
        ]);

        if ($existing === null || $existing->users()->exists()) {
            if ($given === [] && DonationIntakeSteps::contactNeeded($existing)) {
                throw $noContact;
            }

            return;
        }

        foreach ($answers as $contactId => $answer) {
            if (! $claims->contains('contact_id', (int) $contactId) || ! in_array($answer, ['keep', 'remove'], true)) {
                throw ValidationException::withMessages(['contact_answers' => 'That is not a contact on this donor\'s record.']);
            }
        }

        $kept = collect();

        foreach ($claims as $claim) {
            $answer = $answers[$claim->contact_id] ?? null;

            if ($answer === null) {
                throw ValidationException::withMessages([
                    'contact_answers.'.$claim->contact_id => 'Say whether this contact is still correct or should be removed.',
                ]);
            }

            if ($answer === 'keep') {
                $kept->push($claim->contact);
            }
        }

        foreach ($given as $parsed) {
            if ($kept->contains(fn (Contact $contact): bool => $contact->kind === $parsed['kind'])) {
                $isEmail = $parsed['kind'] === ContactKind::Email;

                throw ValidationException::withMessages([
                    ($isEmail ? 'email' : 'phone') => 'This donor already has '.($isEmail ? 'an email' : 'a phone number').' on file. Remove it to give another.',
                ]);
            }
        }

        if ($kept->isEmpty() && $given === []) {
            throw $noContact;
        }
    }

    /**
     * @param  array{kind: ContactKind, value: string, display: string}  $parsed
     */
    public function claim(Donor $donor, array $parsed, ?User $actor, string $description = 'Donor intake gave'): void
    {
        // R4.5: a donor with an account holds no contact of their own; what staff capture goes on the account.
        if (($user = $donor->user) !== null) {
            $this->claimForUser($user, $parsed, $actor, $description);

            return;
        }

        // Another donor may already have claimed the same number; that is
        // allowed, and R1.10 excludes a shared contact from auto-claim.
        $contact = Contact::query()->where('contact', $parsed['value'])->first()
            ?? Contact::create([
                'contact' => $parsed['value'],
                'kind' => $parsed['kind'],
                // Nobody has agreed to terms for a contact only a donor has
                // given, so it is not notified until a user claims it.
                'notify' => false,
            ]);

        // The same donor giving the same contact again is not a second claim.
        $claim = DonorClaimedContact::query()->firstOrCreate([
            'contact_id' => $contact->getKey(),
            'donor_id' => $donor->getKey(),
        ]);

        if (! $claim->wasRecentlyCreated) {
            return;
        }

        $this->audit->record(
            code: 'DONOR_CONTACT_CLAIMED',
            subjectType: 'donors',
            subjectId: $donor->getKey(),
            description: "{$description} {$parsed['kind']->getLabel()} {$parsed['display']}",
            details: ['contact_id' => $contact->getKey(), 'kind' => $parsed['kind']->value],
            actor: $actor,
            // The facility role, as every other staff action records it.
            actorRole: $actor?->bsfStaffAccount !== null
                ? ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value
                : null,
        );
    }

    /**
     * The contact goes on the person's account, unverified until they prove it (R1.3), the way
     * Create account claims one: an unclaimed contact is adopted in place, otherwise a new row is made.
     *
     * @param  array{kind: ContactKind, value: string, display: string}  $parsed
     */
    private function claimForUser(User $user, array $parsed, ?User $actor, string $description): void
    {
        $contact = Contact::query()->where('contact', $parsed['value'])->first();

        // The account already holds it.
        if ($contact !== null && (int) $contact->claiming_user_id === (int) $user->getKey()) {
            return;
        }

        // R6.1: consent to terms is what enables delivery to a contact.
        $notify = (bool) $user->termsconditions_consented;

        if ($contact !== null) {
            $contact->update(['claiming_user_id' => $user->getKey(), 'user_claimed_at' => now(), 'notify' => $notify]);
        } else {
            $contact = Contact::create([
                'contact' => $parsed['value'],
                'kind' => $parsed['kind'],
                'claiming_user_id' => $user->getKey(),
                'user_claimed_at' => now(),
                'notify' => $notify,
                'created_at' => now(),
            ]);
        }

        $this->audit->record(
            code: 'CONTACT_CLAIMED',
            subjectType: 'users',
            subjectId: $user->getKey(),
            description: "{$description} {$parsed['kind']->getLabel()} {$parsed['display']} for the account",
            details: ['contact_id' => $contact->getKey(), 'kind' => $parsed['kind']->value],
            actor: $actor,
            actorRole: $actor?->bsfStaffAccount !== null
                ? ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value
                : null,
        );
    }
}
