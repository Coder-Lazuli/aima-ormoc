<?php

namespace App\Services;

use App\Enums\BsfStaffRole;
use App\Enums\PersonnelKind;
use App\Enums\ProfileBlockStatus;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Support\ActorRole;
use App\Support\NameSuffix;
use App\Support\PersonName;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An administrator's care of the facility's lists of physicians and other personnel: correct a name, move a person to the other
 * list, block them from use, unblock them, fold a duplicate into the right person, and tie a person to their account.
 *
 * Nobody is deleted by being blocked: records name them, and a record of who did a step stays for its retention period.
 * Blocking stops the person being suggested or accepted; it is also how a resigned member's request to stop being used is
 * carried out. Only a merged duplicate's row is deleted, after every record has been moved to the person it was merged into.
 *
 * Every change is one `audits` entry, since this is facility administration, not a clinical event.
 */
final class FacilityPersonnelRoster
{
    public function __construct(private readonly AuditService $audits) {}

    /**
     * Correct the name a person goes by, on the list and on every record that names them, and which list they are on.
     *
     * @param  array<string, mixed>  $identity  last_name, first_name, middle_name, suffix
     */
    public function update(FacilityPersonnel $person, array $identity, PersonnelKind $kind, BsfStaffAccount $actor, ?int $baseVersion = null): FacilityPersonnel
    {
        return DB::transaction(function () use ($person, $identity, $kind, $actor, $baseVersion): FacilityPersonnel {
            $person = $this->lock($person, $actor, $baseVersion);

            $oldName = $person->name;
            $oldKind = $person->kind;

            // A linked person goes by the name on their profile; only which list they are on is the list's to say.
            if ($person->bsf_staff_account_id === null) {
                if (! NameSuffix::isValid($identity['suffix'] ?? null)) {
                    throw ValidationException::withMessages(['suffix' => NameSuffix::message()]);
                }

                $parts = PersonName::parts($identity['last_name'] ?? null, $identity['first_name'] ?? null, $identity['middle_name'] ?? null, $identity['suffix'] ?? null);

                if ($parts['last_name'] === null || $parts['first_name'] === null) {
                    throw ValidationException::withMessages(['last_name' => 'Give the first name and the last name.']);
                }

                $this->assertNameFree($person, $parts);

                $person->fill($parts);
            }

            $person->kind = $kind;

            if (! $person->isDirty(['last_name', 'first_name', 'middle_name', 'suffix', 'kind'])) {
                return $person;
            }

            $person->version = $person->version + 1;
            $person->save();

            $this->carryNameToRecords($person);

            if ($person->name !== $oldName) {
                $this->audit('PERSONNEL_RENAMED', $person, $actor, "Renamed {$oldName} to {$person->name}", ['from' => $oldName, 'to' => $person->name]);
            }

            if ($oldKind !== $person->kind) {
                $this->audit('PERSONNEL_KIND_CHANGED', $person, $actor, "Moved {$person->name} to the {$person->kind->getLabel()} list", ['from' => $oldKind->value, 'to' => $person->kind->value]);
            }

            return $person->refresh();
        });
    }

    /** Stop the person being suggested or accepted. Their records are kept. */
    public function block(FacilityPersonnel $person, BsfStaffAccount $actor, ?int $baseVersion = null): FacilityPersonnel
    {
        return DB::transaction(function () use ($person, $actor, $baseVersion): FacilityPersonnel {
            $person = $this->lock($person, $actor, $baseVersion);

            if ($person->isBlocked()) {
                return $person;
            }

            // Their account is what stops them: suspend it, or block the profile, under Users.
            if ($person->bsf_staff_account_id !== null) {
                throw ValidationException::withMessages([
                    'account' => 'This person has an account. Suspend the account or block the profile under Users instead.',
                ]);
            }

            $person->update(['blocked_at' => now(), 'version' => $person->version + 1]);

            $this->audit('PERSONNEL_BLOCKED', $person, $actor, "Blocked {$person->name} on the facility's list");

            return $person->refresh();
        });
    }

    public function unblock(FacilityPersonnel $person, BsfStaffAccount $actor, ?int $baseVersion = null): FacilityPersonnel
    {
        return DB::transaction(function () use ($person, $actor, $baseVersion): FacilityPersonnel {
            $person = $this->lock($person, $actor, $baseVersion);

            if (! $person->isBlocked()) {
                return $person;
            }

            $person->update(['blocked_at' => null, 'version' => $person->version + 1]);

            $this->audit('PERSONNEL_UNBLOCKED', $person, $actor, "Unblocked {$person->name} on the facility's list");

            return $person->refresh();
        });
    }

    /**
     * Fold a duplicate into the person it really is. Every record that named the duplicate now
     * names the person, under the person's name, and the duplicate's row is deleted.
     */
    public function merge(FacilityPersonnel $duplicate, FacilityPersonnel $into, BsfStaffAccount $actor, ?int $baseVersion = null): FacilityPersonnel
    {
        return DB::transaction(function () use ($duplicate, $into, $actor, $baseVersion): FacilityPersonnel {
            $duplicate = $this->lock($duplicate, $actor, $baseVersion);
            $into = $this->lock($into, $actor);

            if ($duplicate->is($into)) {
                throw ValidationException::withMessages(['into' => 'Choose a different person to merge into.']);
            }

            if ((int) $duplicate->bsf_verified_id !== (int) $into->bsf_verified_id) {
                throw new AuthorizationException('Only people of the same facility can be merged.');
            }

            if ($duplicate->bsf_staff_account_id !== null) {
                throw ValidationException::withMessages([
                    'into' => 'This person has an account. Merge the other entry into this one instead.',
                ]);
            }

            if ($into->isBlocked()) {
                throw ValidationException::withMessages(['into' => 'Choose a person who is not blocked.']);
            }

            // The requests the duplicate ordered must still be ordered by a physician.
            if ($duplicate->kind !== $into->kind) {
                throw ValidationException::withMessages(['into' => 'Choose a person on the same list, or move this one to the other list first.']);
            }

            $moved = 0;

            foreach (DonationAttempt::PERSONNEL_COLUMNS as $column) {
                $moved += DonationAttempt::query()
                    ->where("{$column}_personnel_id", $duplicate->getKey())
                    ->update([$column => $into->name, "{$column}_personnel_id" => $into->getKey()]);
            }

            // The requests the duplicate was the physician of. The query builder, so a request's `updated_at`, which its
            // patient-data retention counts from, is not moved by a list correction.
            $moved += DB::table('blood_requests')
                ->where('physician_personnel_id', $duplicate->getKey())
                ->update(['physician' => $into->name, 'physician_personnel_id' => $into->getKey()]);

            $details = ['merged' => $duplicate->name, 'into' => $into->name, 'records_moved' => $moved];
            $duplicate->delete();

            $this->audit('PERSONNEL_MERGED', $into, $actor, "Merged {$details['merged']} into {$into->name}", $details);

            return $into->refresh();
        });
    }

    /**
     * Tie a person to the staff account that is them. From then on the account supplies the
     * name, and the person is listed once.
     */
    public function linkToAccount(FacilityPersonnel $person, BsfStaffAccount $account, BsfStaffAccount $actor, ?int $baseVersion = null): FacilityPersonnel
    {
        return DB::transaction(function () use ($person, $account, $actor, $baseVersion): FacilityPersonnel {
            $person = $this->lock($person, $actor, $baseVersion);

            if ($person->bsf_staff_account_id !== null) {
                throw ValidationException::withMessages(['account' => 'This person already has an account.']);
            }

            $account->loadMissing('user.profile');

            if (
                (int) $account->bsf_verified_id !== (int) $person->bsf_verified_id
                || $account->user?->profile?->block_status === ProfileBlockStatus::Blocked
            ) {
                throw ValidationException::withMessages(['account' => 'Choose an account of this facility whose profile is not blocked.']);
            }

            if (FacilityPersonnel::query()->where('bsf_staff_account_id', $account->getKey())->exists()) {
                throw ValidationException::withMessages(['account' => 'That account is already tied to another person on the list.']);
            }

            $profile = $account->user?->profile;
            $parts = PersonName::parts($profile?->last_name, $profile?->first_name, $profile?->middle_name, $profile?->suffix);
            $this->assertNameFree($person, $parts);

            $old = $person->name;
            $person->fill($parts);
            $person->bsf_staff_account_id = $account->getKey();
            $person->version = $person->version + 1;
            $person->save();
            $this->carryNameToRecords($person);

            $this->audit('PERSONNEL_LINKED', $person, $actor, "Tied {$old} to the account of {$person->name}", ['from' => $old, 'to' => $person->name]);

            return $person->refresh();
        });
    }

    /**
     * The person, locked, after the actor is shown to be an administrator of their facility and
     * the entry is shown to be as the actor saw it (when they say which version that was).
     */
    private function lock(FacilityPersonnel $person, BsfStaffAccount $actor, ?int $baseVersion = null): FacilityPersonnel
    {
        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
            || (int) $actor->bsf_verified_id !== (int) $person->bsf_verified_id
        ) {
            throw new AuthorizationException('Only an administrator of this facility can change its lists of personnel.');
        }

        $locked = FacilityPersonnel::query()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();

        if ($baseVersion !== null && (int) $baseVersion !== (int) $locked->version) {
            throw ValidationException::withMessages([
                'version' => 'This entry was changed by someone else. The list now shows its current state; check it and try again.',
            ]);
        }

        return $locked;
    }

    /**
     * @param  array{last_name: ?string, first_name: ?string, middle_name: ?string, suffix: ?string}  $parts
     */
    private function assertNameFree(FacilityPersonnel $person, array $parts): void
    {
        $taken = FacilityPersonnel::query()
            ->forFacility($person->bsf_verified_id)
            ->where('identity_key', PersonName::key($parts['last_name'], $parts['first_name'], $parts['middle_name'], $parts['suffix']))
            ->whereKeyNot($person->getKey())
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'last_name' => 'Another person on the lists already has this name. Merge the two instead.',
            ]);
        }
    }

    /** The records show the person under the name the list holds. */
    private function carryNameToRecords(FacilityPersonnel $person): void
    {
        foreach (DonationAttempt::PERSONNEL_COLUMNS as $column) {
            DonationAttempt::query()
                ->where("{$column}_personnel_id", $person->getKey())
                ->update([$column => $person->name]);
        }

        DB::table('blood_requests')
            ->where('physician_personnel_id', $person->getKey())
            ->update(['physician' => $person->name]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function audit(string $code, FacilityPersonnel $person, BsfStaffAccount $actor, string $description, array $details = []): void
    {
        $this->audits->record(
            code: $code,
            subjectType: 'facility_personnel',
            subjectId: $person->getKey(),
            description: $description,
            details: $details,
            actor: $actor->user,
            actorRole: ActorRole::forFacilityStaff($actor)->value,
        );
    }
}
