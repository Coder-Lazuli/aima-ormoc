<?php

namespace App\Actions;

use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Validation\ValidationException;

/**
 * R2.5: at each donation attempt, staff reconfirm the contacts a donor with no account has
 * claimed: each is still correct, which is only logged, or removed, which ends the donor's claim.
 * The contacts staff give in their place are claimed after this (DonorContactIntake), and
 * DonorContactIntake::assertReachable() has already judged the whole set, so this only applies it.
 */
class ReconfirmDonorContactsAction
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<int|string, string>  $answers  contact id => `keep` or `remove`, one for each contact the donor claims
     *
     * @throws ValidationException when the donor has an account, whose contacts are the user's
     */
    public function handle(Donor $donor, array $answers, User $actor, ?string $actorRole = null): void
    {
        if ($donor->user !== null) {
            throw ValidationException::withMessages(['contact' => 'This donor has an account: their contacts are the user\'s.']);
        }

        $donor->claimedContacts()->with('contact')->get()->each(function (DonorClaimedContact $claim) use ($donor, $answers, $actor, $actorRole): void {
            $contact = $claim->contact;
            $answer = $answers[$claim->contact_id] ?? null;

            if ($contact === null || ! in_array($answer, ['keep', 'remove'], true)) {
                throw ValidationException::withMessages(['contact_answers.'.$claim->contact_id => 'Say whether this contact is still correct or should be removed.']);
            }

            if ($answer === 'remove') {
                $contact->releaseDonorClaimOf($donor->getKey(), 'removed at donation intake', $actor, $actorRole);

                return;
            }

            $this->audit->record(
                code: 'CONTACT_RECONFIRMED',
                subjectType: 'donors',
                subjectId: $donor->getKey(),
                description: "Reconfirmed {$contact->kind->getLabel()} {$contact->contact} at donation intake",
                details: ['contact_id' => $contact->getKey(), 'kind' => $contact->kind->value],
                actor: $actor,
                actorRole: $actorRole,
            );
        });
    }
}
