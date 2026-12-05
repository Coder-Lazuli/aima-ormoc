<?php

namespace App\Actions;

use App\Enums\ContactKind;
use App\Enums\ProfileBlockStatus;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Support\ActorRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.5: a blood bank administrator adds a contact to, or removes one from, a donor who has no account.
 *
 * A donor holds at most one email and one phone number, so a kind the donor already holds cannot be
 * added again: the old one is removed first. The same checks as at intake apply to what is given
 * (DonorContactIntake), and a donor with an account holds no contact of their own, so they are refused.
 * Removing a contact may leave the donor with none; they are asked for one at their next visit.
 */
class ManageDonorContactsAction
{
    public function __construct(private readonly DonorContactIntake $intake) {}

    /**
     * @param  array<string, mixed>  $data  `email` and `phone`
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function add(Donor $donor, array $data, User $actor): void
    {
        DB::transaction(function () use ($donor, $data, $actor): void {
            $donor = $this->guard($donor, $actor);

            $given = $this->intake->parse($data, $donor->profile);

            if ($given === []) {
                throw ValidationException::withMessages(['email' => 'Give an email address or a phone number.']);
            }

            foreach ($given as $parsed) {
                if ($this->holds($donor, $parsed['kind'])) {
                    $isEmail = $parsed['kind'] === ContactKind::Email;

                    throw ValidationException::withMessages([
                        ($isEmail ? 'email' : 'phone') => 'This donor already has '.($isEmail ? 'an email' : 'a phone number').'. Remove it first.',
                    ]);
                }
            }

            foreach ($given as $parsed) {
                $this->intake->claim($donor, $parsed, $actor, 'A blood bank administrator added');
            }
        });
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function remove(Donor $donor, Contact $contact, User $actor): void
    {
        DB::transaction(function () use ($donor, $contact, $actor): void {
            $donor = $this->guard($donor, $actor);

            if (! $donor->claimedContacts()->where('contact_id', $contact->getKey())->exists()) {
                throw ValidationException::withMessages(['contact_id' => 'This contact is not one of the donor\'s.']);
            }

            $contact->releaseDonorClaimOf(
                $donor->getKey(),
                'removed by a blood bank administrator',
                $actor,
                $actor->bsfStaffAccount !== null ? ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value : null,
            );
        });
    }

    /**
     * Only a blood bank administrator, only for a donor with no account, and not for a blocked profile.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function guard(Donor $donor, User $actor): Donor
    {
        $donor = Donor::query()->with('profile')->whereKey($donor->getKey())->lockForUpdate()->firstOrFail();

        if (! app(ManageableAccounts::class)->isBloodBankAdministrator($actor)) {
            throw new AuthorizationException('Only an administrator of a blood bank can change a donor\'s contacts.');
        }

        if ($donor->profile?->block_status === ProfileBlockStatus::Blocked) {
            throw new AuthorizationException('A blocked donor\'s details cannot be changed.');
        }

        if ($donor->user !== null) {
            throw ValidationException::withMessages(['contact' => 'This donor has an account: their contacts are the user\'s.']);
        }

        return $donor;
    }

    private function holds(Donor $donor, ContactKind $kind): bool
    {
        return $donor->claimedContacts()->whereHas('contact', fn ($contact) => $contact->where('kind', $kind->value))->exists();
    }
}
