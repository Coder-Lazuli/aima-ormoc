<?php

namespace App\Services\Access;

use App\Actions\RegisterAccountAction;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\ProfileBlockStatus;
use App\Models\AppAdminAccount;
use App\Models\BsfStaffAccount;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * R1.18: who may see whom, and which parts of a person each actor may change.
 *
 * Three questions, answered separately because a profile and its contacts are shared by
 * every access a person holds while each access has its own authority:
 *
 *  - canView: does the actor reach the person at all? A blood bank reaches every donor (a
 *    person with a donor record), a facility administrator also the staff at their own
 *    facility, an app administrator everyone. Everything a person holds is then shown.
 *  - Access actions: each access is changed only by whoever has authority over it (Donor:
 *    blood bank administrators; staff: the administrator of that facility; App
 *    Administrator: app administrators). Suspending one never touches the others.
 *  - canManage: the person's profile, contacts and password links. App administrators
 *    always; a blood bank for any donor; otherwise only when every access the person holds
 *    is within the actor's authority. Anyone who holds App Administrator access is changed
 *    by app administrators alone.
 *
 * Checked from stored facts only (account role + facility), never the derived four-way
 * label (AGENTS.md §5). The UI offers exactly what this allows and the actions re-check it,
 * so the two cannot drift apart.
 */
class ManageableAccounts
{
    public function __construct(private readonly GrantableAccess $grantable) {}

    /**
     * The accesses a person holds, whatever their state.
     *
     * @return list<'app_admin'|'bsf_staff'|'donor'>
     */
    public function accessesOf(User $target): array
    {
        $held = [];

        if ($target->appAdminAccount()->exists()) {
            $held[] = 'app_admin';
        }

        if ($target->bsfStaffAccount()->exists()) {
            $held[] = 'bsf_staff';
        }

        if ($target->donorAccount()->exists()) {
            $held[] = 'donor';
        }

        return $held;
    }

    /** A donor: holds Donor access, or has a donor record (created at a first donation attempt). */
    public function isDonor(User $target): bool
    {
        return $target->donorAccount()->exists() || RegisterAccountAction::donorRecordExists($target->profile_id);
    }

    /** Whether the actor reaches the person at all: they appear in the actor's list and can be opened. */
    public function canView(User $actor, User $target): bool
    {
        return $target->profile !== null && $this->canViewProfile($actor, $target->profile);
    }

    /**
     * The same question for a person, whether or not they have an account (R1.18). A blood bank
     * reaches every donor, with or without a user account; a facility administrator also the
     * staff of their own facility; an app administrator everyone who holds an account (a person
     * with none has not accepted the terms, so their details are the blood bank's to see).
     */
    public function canViewProfile(User $actor, Profile $profile): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return $profile->users()->exists();
        }

        $staff = $this->activeStaff($actor);

        if ($staff === null) {
            return false;
        }

        // A blocked person is out of everyone's lists but those who may lift the block (R2.2).
        if ($profile->block_status === ProfileBlockStatus::Blocked) {
            return $this->canLiftBlock($actor, $profile);
        }

        if ($this->isBloodBank($staff) && $this->isDonorProfile($profile)) {
            return true;
        }

        return $this->isFacilityAdministrator($staff)
            && $profile->users()->whereHas('bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', $staff->bsf_verified_id))->exists();
    }

    /** A donor: has a donor record (made at a first donation attempt), or holds Donor access. */
    public function isDonorProfile(Profile $profile): bool
    {
        return Donor::query()->where('profile_id', $profile->getKey())->exists()
            || $profile->users()->whereHas('donorAccount')->exists();
    }

    /**
     * The people the actor reaches as profiles, the same answer as canViewProfile() for every
     * person, for the Users list (formerly Persons). Nobody for an actor who reaches no one.
     *
     * @param  Builder<Profile>  $query
     * @return Builder<Profile>
     */
    public function scopeProfilesTo(Builder $query, User $actor): Builder
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return $query->whereHas('users');
        }

        $staff = $this->activeStaff($actor);

        if ($staff === null || ! ($this->isBloodBank($staff) || $this->isFacilityAdministrator($staff))) {
            return $query->whereRaw('1 = 0');
        }

        $donors = fn (Builder $donor): Builder => $donor->whereIn('id', Donor::query()->select('profile_id'))
            ->orWhereHas('users', fn (Builder $user) => $user->whereHas('donorAccount'));

        return $query->where(function (Builder $visible) use ($staff, $donors): void {
            $visible->where(function (Builder $open) use ($staff, $donors): void {
                $open->where('block_status', '!=', ProfileBlockStatus::Blocked->value)->where(function (Builder $reach) use ($staff, $donors): void {
                    if ($this->isBloodBank($staff)) {
                        $reach->orWhere($donors);
                    }

                    if ($this->isFacilityAdministrator($staff)) {
                        $reach->orWhereHas('users', fn (Builder $user) => $user->whereHas('bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', $staff->bsf_verified_id)));
                    }
                });
            });

            // A facility administrator also reaches the blocked people they may lift (canLiftBlock()): their
            // own staff, and for a blood bank any donor.
            if ($this->isFacilityAdministrator($staff)) {
                $visible->orWhere(fn (Builder $blocked) => $blocked->where('block_status', ProfileBlockStatus::Blocked->value)
                    ->where(function (Builder $lift) use ($staff, $donors): void {
                        $lift->orWhereHas('users', fn (Builder $user) => $user->whereHas('bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', $staff->bsf_verified_id)));

                        if ($this->isBloodBank($staff)) {
                            $lift->orWhere($donors);
                        }
                    }));
            }
        });
    }

    /**
     * The people the actor reaches, as a query: the same answer as canView() for every person,
     * for the Accounts list. Nobody for an actor who reaches no one.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeTo(Builder $query, User $actor): Builder
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return $query;
        }

        $staff = $this->activeStaff($actor);

        if ($staff === null || ! ($this->isBloodBank($staff) || $this->isFacilityAdministrator($staff))) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $reach) use ($staff): void {
            if ($this->isBloodBank($staff)) {
                $reach->orWhereHas('donorAccount')
                    ->orWhereIn('profile_id', Donor::query()->select('profile_id'));
            }

            if ($this->isFacilityAdministrator($staff)) {
                $reach->orWhereHas('bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', $staff->bsf_verified_id));
            }
        });
    }

    /** Whether the actor's list includes blocked people (R2.2): an app admin, or a facility administrator (their staff, and for a blood bank, donors). */
    public function reachesBlockedPeople(User $actor): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return true;
        }

        $staff = $this->activeStaff($actor);

        return $staff !== null && $this->isFacilityAdministrator($staff);
    }

    /** An active administrator of a blood bank, and no one else: not plain staff, not a blood station, not an app administrator. */
    public function isBloodBankAdministrator(User $actor): bool
    {
        $staff = $this->activeStaff($actor);

        return $staff !== null && $this->isBloodBank($staff) && $this->isFacilityAdministrator($staff);
    }

    /** Whether the actor may find blocked donors to unblock them (R2.2): an administrator of a blood bank, and no one else. */
    public function reachesBlockedDonors(User $actor): bool
    {
        return $this->isBloodBankAdministrator($actor);
    }

    /** A blood station administrator's whole list is their own facility's staff. */
    public function listsOnlyOwnStaff(User $actor): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return false;
        }

        $staff = $this->activeStaff($actor);

        return $staff !== null && $this->isFacilityAdministrator($staff) && ! $this->isBloodBank($staff);
    }

    /** A blood bank administrator's list is more than their staff, so their own staff are a queue of their own. */
    public function hasOwnStaffQueue(User $actor): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return false;
        }

        $staff = $this->activeStaff($actor);

        return $staff !== null && $this->isFacilityAdministrator($staff) && $this->isBloodBank($staff);
    }

    /** Whether the actor's list includes people with no account: a blood bank, for its donors. Not an app admin. */
    public function reachesPeopleWithNoAccount(User $actor): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return false;
        }

        $staff = $this->activeStaff($actor);

        return $staff !== null && $this->isBloodBank($staff);
    }

    /**
     * Whether the actor gets an Accounts page at all: a blood bank (staff or administrator), or
     * the administrator of a blood station. Plain blood station staff reach no one (R4.4).
     */
    public function hasAccountsPage(User $actor): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return true;
        }

        $staff = $this->activeStaff($actor);

        return $staff !== null && ($this->isBloodBank($staff) || $this->isFacilityAdministrator($staff));
    }

    /**
     * A blocked person is read-only (R2.2): nothing about them is changed except lifting the block.
     * Change the profile and contacts, send a password reset link, replace or verify a
     * contact, and add access that needs that standing.
     */
    public function canManage(User $actor, User $target): bool
    {
        if ($this->isBlocked($target)) {
            return false;
        }

        if ($this->grantable->isActiveAppAdmin($actor)) {
            return true;
        }

        $staff = $this->activeStaff($actor);

        if ($staff === null || $target->appAdminAccount()->exists()) {
            return false;
        }

        if ($this->isBloodBank($staff) && $this->isDonor($target)) {
            return true;
        }

        // Otherwise every access the person holds has to be one the actor has authority over.
        return ! $this->isDonor($target)
            && $this->isFacilityAdministrator($staff)
            && $this->staffFacilityOf($target) === (int) $staff->bsf_verified_id;
    }

    /**
     * Edit a profile: the actor must be able to manage everyone who holds an account on it.
     * A profile nobody has an account on (a walk-in donor) holds no access, so whoever reaches
     * it (a blood bank, for a donor, or an app administrator) may correct it.
     */
    public function canEditProfile(User $actor, Profile $profile): bool
    {
        if ($profile->block_status === ProfileBlockStatus::Blocked) {
            return false;
        }

        $users = $profile->users;

        if ($users->isEmpty()) {
            return $this->canViewProfile($actor, $profile);
        }

        return $users->every(fn (User $user): bool => $this->canManage($actor, $user));
    }

    /**
     * The accesses the Add access form lists for this person: those the actor may grant
     * and the person does not hold. Each says whether it can be granted right now and,
     * when not, why, so the form can show it disabled with the reason instead of letting
     * it be submitted and refused. Empty when the actor may add nothing here.
     *
     * @return array<string, array{label: string, available: bool, reason: string|null}>
     */
    public function addAccessOptions(User $actor, User $target): array
    {
        if (! $this->canView($actor, $target)) {
            return [];
        }

        $options = [];

        if ($this->grantable->canGrantDonor($actor) && ! $target->donorAccount()->exists()) {
            $hasRecord = RegisterAccountAction::donorRecordExists($target->profile_id);

            $options['donor'] = [
                'label' => 'Donor',
                'available' => $hasRecord,
                'reason' => $hasRecord ? null : 'This person has no donor record yet. One is created at a first donation attempt.',
            ];
        }

        if ($this->canAddBsfStaff($actor, $target, ignoreFacilities: true)) {
            $hasFacility = $this->grantable->facilitiesFor($actor)->isNotEmpty();

            $options['bsf_staff'] = [
                'label' => 'BSF Staff',
                'available' => $hasFacility,
                'reason' => $hasFacility ? null : 'There is no active verified facility to grant access for.',
            ];
        }

        if ($this->canAddAppAdmin($actor, $target)) {
            $options['app_admin'] = ['label' => 'App Administrator', 'available' => true, 'reason' => null];
        }

        return $options;
    }

    /** The access selected by default: Donor, else BSF Staff, else App Administrator, whichever is available first. */
    public function defaultAddAccess(User $actor, User $target): ?string
    {
        foreach ($this->addAccessOptions($actor, $target) as $kind => $option) {
            if ($option['available']) {
                return $kind;
            }
        }

        return null;
    }

    public function canAddDonor(User $actor, User $target): bool
    {
        return ! $this->isBlocked($target)
            && $this->canView($actor, $target)
            && $this->grantable->canGrantDonor($actor)
            && ! $target->donorAccount()->exists();
    }

    public function canAddBsfStaff(User $actor, User $target, bool $ignoreFacilities = false): bool
    {
        return $this->grantable->mayGrantBsfStaff($actor)
            && $this->canManage($actor, $target)
            && ($ignoreFacilities || $this->grantable->facilitiesFor($actor)->isNotEmpty())
            && ! $target->bsfStaffAccount()->exists();
    }

    public function canAddAppAdmin(User $actor, User $target): bool
    {
        return ! $this->isBlocked($target)
            && $this->grantable->canGrantAppAdmin($actor)
            && ! $target->appAdminAccount()->exists();
    }

    /** Whether any "add access" option is open to this actor for this person. */
    public function canAddAnyAccess(User $actor, User $target): bool
    {
        return $this->canAddDonor($actor, $target)
            || $this->canAddBsfStaff($actor, $target)
            || $this->canAddAppAdmin($actor, $target);
    }

    /** Suspend or reactivate a donor access: an app admin, or a blood bank administrator. Not plain staff. */
    public function canManageDonorAccess(User $actor, User $target): bool
    {
        if ($this->isBlocked($target)) {
            return false;
        }

        if ($this->grantable->isActiveAppAdmin($actor)) {
            return true;
        }

        $staff = $this->activeStaff($actor);

        return $staff !== null
            && $this->isBloodBank($staff)
            && $this->isFacilityAdministrator($staff)
            && $this->isDonor($target);
    }

    /** Revoke a contact, verified or not (R1.12): app admin only. Staff replace unverified ones (R1.19). */
    public function canRevokeContact(User $actor): bool
    {
        return $this->grantable->isActiveAppAdmin($actor);
    }

    /**
     * Block a profile (R2.2), which is the person withdrawing consent and suspends every access they
     * hold. Blocking is for someone with authority over every staff and App Administrator access the
     * person holds (Donor access is the person's own and does not count against them): an app admin
     * for anyone who holds an account; a facility administrator for their own facility's staff, even
     * a donor, and a blood bank administrator for any donor as well. Not for someone who holds App
     * Administrator access or staff access at another facility, and not for one's own profile.
     */
    public function canBlockProfile(User $actor, Profile $profile): bool
    {
        if (! $this->canLiftBlock($actor, $profile)) {
            return false;
        }

        if ($this->grantable->isActiveAppAdmin($actor)) {
            return true;
        }

        $facility = (int) $this->activeStaff($actor)->bsf_verified_id;

        return ! $profile->users()->whereKey($actor->getKey())->exists()
            && ! $profile->users()->whereHas('appAdminAccount')->exists()
            && ! $profile->users()->whereHas('bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', '!=', $facility))->exists();
    }

    /**
     * See a blocked person and lift the block. Wider than blocking: unblocking reactivates nothing, and
     * facility staff can already lift any blocked donor through a donation attempt (R2.3). An app admin
     * for anyone who holds an account; a facility administrator for their own staff, and a blood bank
     * administrator for any donor as well.
     */
    public function canLiftBlock(User $actor, Profile $profile): bool
    {
        if ($this->grantable->isActiveAppAdmin($actor)) {
            return $profile->users()->exists();
        }

        $staff = $this->activeStaff($actor);

        if ($staff === null || ! $this->isFacilityAdministrator($staff)) {
            return false;
        }

        return ($this->isBloodBank($staff) && $this->isDonorProfile($profile))
            || $profile->users()->whereHas('bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', $staff->bsf_verified_id))->exists();
    }

    /**
     * R2.11: why a person may not block their own profile, or null when they may. Anyone may, except the last
     * active App Administrator and a facility's only active administrator: the block would leave nobody to
     * lift it or to run the system or facility.
     */
    public function ownBlockRefusal(User $user): ?string
    {
        $admin = $user->appAdminAccount;

        if ($admin !== null && ! $admin->suspended && ! AppAdminAccount::query()->where('suspended', false)->whereKeyNot($admin->getKey())->exists()) {
            return 'You are the last active App Administrator. Another App Administrator must be active before you can stop the use of your data.';
        }

        $staff = $user->bsfStaffAccount;

        if ($staff !== null
            && ! $staff->suspended
            && $staff->role === BsfStaffRole::Administrator->value
            && ! BsfStaffAccount::query()
                ->forFacility($staff->bsf_verified_id)
                ->whereKeyNot($staff->getKey())
                ->where('role', BsfStaffRole::Administrator->value)
                ->where('suspended', false)
                ->exists()) {
            return 'You are your facility\'s only active administrator. Another administrator must be active before you can stop the use of your data.';
        }

        return null;
    }

    /** Whether the person's profile is blocked (R2.2): they can be seen, and unblocked, but not changed. */
    public function isBlocked(User $user): bool
    {
        return $user->profile?->block_status === ProfileBlockStatus::Blocked;
    }

    private function activeStaff(User $actor): ?BsfStaffAccount
    {
        $staff = $actor->bsfStaffAccount;

        return $staff?->isActive() === true ? $staff : null;
    }

    private function isFacilityAdministrator(BsfStaffAccount $staff): bool
    {
        return $staff->role === BsfStaffRole::Administrator->value;
    }

    private function isBloodBank(BsfStaffAccount $staff): bool
    {
        return $staff->bsfVerified?->kind === BsfKind::BloodBank;
    }

    /** The facility the person's staff access is at, or null when they hold none. */
    private function staffFacilityOf(User $target): ?int
    {
        $facility = $target->bsfStaffAccount()->value('bsf_verified_id');

        return $facility === null ? null : (int) $facility;
    }
}
