<?php

namespace App\Services;

use App\Enums\PersonnelKind;
use App\Enums\ProfileBlockStatus;
use App\Models\BsfStaffAccount;
use App\Models\FacilityPersonnel;
use App\Models\Profile;
use App\Support\NameSuffix;
use App\Support\PersonName;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.8, R5.1 (drafted, B166): the physicians and other personnel a facility can name, and how a choice becomes a person.
 *
 * Two sources, read together so nothing is copied and nothing drifts:
 *   - the facility's active staff accounts, by their profile name (other personnel only);
 *   - the list (`facility_personnel`) of everyone else, and of account holders marked as physicians.
 * A list entry linked to an account is not offered twice; the account supplies the name.
 *
 * Staff choose a person from the list, or add one there with the form's four name parts; any staff member may add a colleague
 * at the desk. A person an administrator has blocked is refused, not re-added, because they asked not to be used. The same goes
 * for an account holder whose profile is blocked. A suspended account is not that: suspension limits what the person can do in
 * the system, and the person can still be named as having done a step.
 *
 * A choice is a list entry (its id, or `p:<id>`), an account that has no entry yet (`a:<account id>`), or an array of the four
 * name parts to add.
 */
final class FacilityPersonnelDirectory
{
    /**
     * The people to offer at a facility, as choice => name, alphabetical, one per person. A kind limits it to that list; the
     * steps of a donation take everyone, since a physician may do a step too.
     *
     * @return array<string, string>
     */
    public function options(int|string $bsfVerifiedId, ?PersonnelKind $kind = null): array
    {
        $listed = FacilityPersonnel::query()
            ->forFacility($bsfVerifiedId)
            ->active()
            ->when($kind !== null, fn ($query) => $query->ofKind($kind))
            ->with('account.user.profile')
            ->get()
            ->reject(fn (FacilityPersonnel $person): bool => $person->isProfileBlocked());

        $people = $listed->mapWithKeys(fn (FacilityPersonnel $person): array => ['p:'.$person->getKey() => $this->nameOf($person)]);

        // An account holder with no entry yet is offered under the name on their profile; physicians are only those marked so.
        if ($kind !== PersonnelKind::Physician) {
            $hasEntry = FacilityPersonnel::query()->whereNotNull('bsf_staff_account_id')->pluck('bsf_staff_account_id')->all();

            $accounts = BsfStaffAccount::query()
                ->forFacility($bsfVerifiedId)
                ->with('user.profile')
                ->get()
                ->reject(fn (BsfStaffAccount $account): bool => in_array($account->getKey(), $hasEntry, true) || $this->isBlocked($account))
                ->mapWithKeys(fn (BsfStaffAccount $account): array => ['a:'.$account->getKey() => (string) $account->user?->name])
                ->filter(fn (string $name): bool => trim($name) !== '');

            $people = $people->union($accounts);
        }

        return $people
            ->sortBy(fn (string $name): string => mb_strtolower($name))
            ->all();
    }

    /** The choice that stands for a staff member's own entry: their entry on the list if they have one, else their account. */
    public function choiceFor(BsfStaffAccount $account): string
    {
        $entry = FacilityPersonnel::query()->where('bsf_staff_account_id', $account->getKey())->value('id');

        return $entry !== null ? 'p:'.$entry : 'a:'.$account->getKey();
    }

    /** The name a choice is offered under, or the choice itself when it is not on offer. */
    public function labelOf(int|string $bsfVerifiedId, int|string $choice): string
    {
        return $this->options($bsfVerifiedId)[(string) $choice] ?? (string) $choice;
    }

    /**
     * The person a choice stands for at this facility.
     *
     * @param  int|string|FacilityPersonnel|array<string, mixed>  $choice  an entry, its id or `p:<id>`, `a:<account id>`, or the name parts to add
     * @param  string  $field  the form field a refusal is shown on
     * @param  PersonnelKind|null  $kind  the list the person has to be on (Physician); null takes anyone
     *
     * @throws ValidationException when nothing was chosen, the person is not on the facility's list, is blocked or is not of the kind asked
     */
    public function resolve(int|string $bsfVerifiedId, int|string|FacilityPersonnel|array $choice, BsfStaffAccount $recorder, string $field = 'name', ?PersonnelKind $kind = null): FacilityPersonnel
    {
        if (is_array($choice)) {
            return $this->add($bsfVerifiedId, $choice, $recorder, $kind ?? PersonnelKind::Other, $field);
        }

        if ($choice instanceof FacilityPersonnel) {
            $choice = $choice->getKey();
        }

        $choice = trim((string) $choice);

        if ($choice === '') {
            throw ValidationException::withMessages([$field => $kind === PersonnelKind::Physician ? 'Choose the physician.' : 'Choose the person.']);
        }

        if (str_starts_with($choice, 'a:')) {
            if ($kind === PersonnelKind::Physician) {
                throw $this->notOnList($field, $kind);
            }

            return $this->fromAccount($bsfVerifiedId, substr($choice, 2), $recorder, $field);
        }

        $id = str_starts_with($choice, 'p:') ? substr($choice, 2) : $choice;

        $person = ctype_digit($id)
            ? FacilityPersonnel::query()->forFacility($bsfVerifiedId)->with('account.user.profile')->find((int) $id)
            : null;

        if ($person === null) {
            throw $this->notOnList($field, $kind);
        }

        if ($person->isBlocked()) {
            throw $this->blocked($field);
        }

        if ($person->isProfileBlocked()) {
            throw $this->profileBlocked($field);
        }

        if ($kind === PersonnelKind::Physician && ! $person->isPhysician()) {
            throw $this->notOnList($field, $kind);
        }

        return $this->syncFromAccount($person);
    }

    /**
     * Add a person to the facility's list from the four name parts, or find the one already there under the same name. A name that
     * belongs to one of the facility's accounts is linked to it.
     *
     * @param  array<string, mixed>  $identity  last_name, first_name, middle_name, suffix
     *
     * @throws ValidationException when a name is missing, the suffix is not generational, or the person is blocked or is on the other list
     */
    public function add(int|string $bsfVerifiedId, array $identity, BsfStaffAccount $recorder, PersonnelKind $kind = PersonnelKind::Other, string $field = 'name'): FacilityPersonnel
    {
        $parts = $this->partsOf($identity, $field);

        if ($parts['first_name'] === null) {
            throw ValidationException::withMessages([$field => 'Give the first name and the last name.']);
        }

        return $this->create($bsfVerifiedId, $parts, $recorder, $kind, $field);
    }

    /**
     * Add a person from a name written as one line (a seeded record, an imported one): the last word is the last name and the
     * first the first name. The forms never use this; they ask for the parts.
     */
    public function fromLine(int|string $bsfVerifiedId, string $line, BsfStaffAccount $recorder, PersonnelKind $kind = PersonnelKind::Other, string $field = 'name'): FacilityPersonnel
    {
        $parts = PersonName::fromLine($line);

        if ($parts['last_name'] === null) {
            throw ValidationException::withMessages([$field => 'Give the name of the person.']);
        }

        return $this->create($bsfVerifiedId, $parts, $recorder, $kind, $field);
    }

    /**
     * @param  array{last_name: ?string, first_name: ?string, middle_name: ?string, suffix: ?string}  $parts
     */
    private function create(int|string $bsfVerifiedId, array $parts, BsfStaffAccount $recorder, PersonnelKind $kind, string $field): FacilityPersonnel
    {
        $key = PersonName::key($parts['last_name'], $parts['first_name'], $parts['middle_name'], $parts['suffix']);

        return DB::transaction(function () use ($bsfVerifiedId, $parts, $key, $recorder, $kind, $field): FacilityPersonnel {
            $existing = FacilityPersonnel::query()
                ->forFacility($bsfVerifiedId)
                ->where('identity_key', $key)
                ->with('account.user.profile')
                ->lockForUpdate()
                ->first();

            $account = $this->accountFor($bsfVerifiedId, $key);

            if ($account !== null && $this->isBlocked($account)) {
                throw $this->profileBlocked($field);
            }

            if ($existing !== null) {
                return $this->usingExisting($existing, $account, $kind, $field);
            }

            if ($account !== null) {
                // The account holder may already have an entry under another spelling; that entry is theirs, whatever it says.
                $linked = FacilityPersonnel::query()->where('bsf_staff_account_id', $account->getKey())->with('account.user.profile')->first();

                if ($linked !== null) {
                    return $this->usingExisting($linked, $account, $kind, $field);
                }
            }

            try {
                return FacilityPersonnel::query()->create([
                    'bsf_verified_id' => $bsfVerifiedId,
                    'kind' => $kind->value,
                    // An account holder goes by the name on their profile, however it was typed.
                    ...($account !== null ? $this->partsOfProfile($account->user?->profile) : $parts),
                    'bsf_staff_account_id' => $account?->getKey(),
                    'created_by' => $recorder->getKey(),
                ]);
            } catch (QueryException $e) {
                // Two staff added the same new person at once: the other's entry is the person.
                $won = FacilityPersonnel::query()->forFacility($bsfVerifiedId)->where('identity_key', $key)->with('account.user.profile')->first();

                if ($won === null) {
                    throw $e;
                }

                return $this->usingExisting($won, $account, $kind, $field);
            }
        });
    }

    /** A person who is already on the list, taken as the one meant, unless they are blocked or are on the other list. */
    private function usingExisting(FacilityPersonnel $existing, ?BsfStaffAccount $account, PersonnelKind $kind, string $field): FacilityPersonnel
    {
        if ($existing->isBlocked()) {
            throw $this->blocked($field);
        }

        if ($existing->isProfileBlocked()) {
            throw $this->profileBlocked($field);
        }

        // A physician may be chosen for a step, but a person on the other list is not a physician until an administrator says so.
        if ($kind === PersonnelKind::Physician && ! $existing->isPhysician()) {
            throw ValidationException::withMessages([$field => 'This person is on the Other Personnel list, not the physicians. Ask an administrator to move them.']);
        }

        // An account added after the person was first entered: from now on it is that person.
        if ($existing->bsf_staff_account_id === null && $account !== null && ! $this->hasEntry($account)) {
            $existing->update(['bsf_staff_account_id' => $account->getKey(), 'version' => $existing->version + 1]);
        }

        return $this->syncFromAccount($existing);
    }

    /** The entry of an account holder, made the first time they are named. */
    private function fromAccount(int|string $bsfVerifiedId, string $accountId, BsfStaffAccount $recorder, string $field): FacilityPersonnel
    {
        $account = BsfStaffAccount::query()->forFacility($bsfVerifiedId)->with('user.profile')->find($accountId);

        if ($account === null) {
            throw $this->notOnList($field, null);
        }

        if ($this->isBlocked($account)) {
            throw $this->profileBlocked($field);
        }

        return DB::transaction(function () use ($account, $bsfVerifiedId, $recorder, $field): FacilityPersonnel {
            $existing = FacilityPersonnel::query()->where('bsf_staff_account_id', $account->getKey())->with('account.user.profile')->lockForUpdate()->first();

            if ($existing !== null) {
                return $this->usingExisting($existing, $account, PersonnelKind::Other, $field);
            }

            $parts = $this->partsOfProfile($account->user?->profile);
            $key = PersonName::key($parts['last_name'], $parts['first_name'], $parts['middle_name'], $parts['suffix']);

            // The same person may have been entered by hand before the account existed.
            $entered = FacilityPersonnel::query()->forFacility($bsfVerifiedId)->where('identity_key', $key)->whereNull('bsf_staff_account_id')->lockForUpdate()->first();

            if ($entered !== null) {
                $entered->update(['bsf_staff_account_id' => $account->getKey(), 'version' => $entered->version + 1]);

                return $this->usingExisting($entered->refresh(), $account, PersonnelKind::Other, $field);
            }

            return FacilityPersonnel::query()->create([
                'bsf_verified_id' => $bsfVerifiedId,
                'kind' => PersonnelKind::Other->value,
                ...$parts,
                'bsf_staff_account_id' => $account->getKey(),
                'created_by' => $recorder->getKey(),
            ])->load('account.user.profile');
        });
    }

    /** A linked entry goes by the name on the account's profile, as it is now. */
    private function syncFromAccount(FacilityPersonnel $person): FacilityPersonnel
    {
        $profile = $person->account?->user?->profile;

        if ($profile === null) {
            return $person;
        }

        $parts = $this->partsOfProfile($profile);

        $person->fill($parts);

        if ($person->isDirty(['last_name', 'first_name', 'middle_name', 'suffix'])) {
            $person->version = $person->version + 1;
            $person->save();
        }

        return $person;
    }

    /** The name a person is offered under: the account's profile name for a linked entry, else the entry's own. */
    private function nameOf(FacilityPersonnel $person): string
    {
        $profile = $person->account?->user?->profile;

        return $profile === null
            ? $person->name
            : PersonName::display($profile->last_name, $profile->first_name, $profile->middle_name, $profile->suffix);
    }

    /**
     * @return array{last_name: ?string, first_name: ?string, middle_name: ?string, suffix: ?string}
     */
    private function partsOfProfile(?Profile $profile): array
    {
        return PersonName::parts($profile?->last_name, $profile?->first_name, $profile?->middle_name, $profile?->suffix);
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return array{last_name: ?string, first_name: ?string, middle_name: ?string, suffix: ?string}
     */
    private function partsOf(array $identity, string $field): array
    {
        if (! NameSuffix::isValid($identity['suffix'] ?? null)) {
            throw ValidationException::withMessages([$field => NameSuffix::message()]);
        }

        $parts = PersonName::parts($identity['last_name'] ?? null, $identity['first_name'] ?? null, $identity['middle_name'] ?? null, $identity['suffix'] ?? null);

        if ($parts['last_name'] === null) {
            throw ValidationException::withMessages([$field => 'Give the first name and the last name.']);
        }

        return $parts;
    }

    /** The account of this facility whose profile name is this one, if any (suspended or not). */
    private function accountFor(int|string $bsfVerifiedId, string $key): ?BsfStaffAccount
    {
        return BsfStaffAccount::query()
            ->forFacility($bsfVerifiedId)
            ->with('user.profile')
            ->get()
            ->first(function (BsfStaffAccount $account) use ($key): bool {
                $parts = $this->partsOfProfile($account->user?->profile);

                return PersonName::key($parts['last_name'], $parts['first_name'], $parts['middle_name'], $parts['suffix']) === $key;
            });
    }

    private function isBlocked(BsfStaffAccount $account): bool
    {
        return $account->user?->profile?->block_status === ProfileBlockStatus::Blocked;
    }

    private function hasEntry(BsfStaffAccount $account): bool
    {
        return FacilityPersonnel::query()->where('bsf_staff_account_id', $account->getKey())->exists();
    }

    private function notOnList(string $field, ?PersonnelKind $kind): ValidationException
    {
        return ValidationException::withMessages([
            $field => $kind === PersonnelKind::Physician ? 'Choose a physician from the list.' : 'Choose a person from the list.',
        ]);
    }

    private function profileBlocked(string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => 'This person\'s profile is blocked, so their name cannot be used.',
        ]);
    }

    private function blocked(string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => 'This person has been blocked on the facility\'s list. Ask an administrator.',
        ]);
    }
}
