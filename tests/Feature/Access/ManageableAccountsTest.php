<?php

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\AppAdminAccount;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use Illuminate\Support\Str;

/**
 * R1.18: who may see whom, and which parts of a person each actor may change. A blood bank
 * reaches every donor; a facility administrator also their own facility's staff; blood stations
 * reach no donors at all.
 */
beforeEach(function (): void {
    $this->facility = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->station = BsfVerified::factory()->create(['kind' => BsfKind::BloodStation->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->rules = app(ManageableAccounts::class);
});

function maStaff(BsfVerified $facility, BsfStaffRole $role, bool $suspended = false): User
{
    $user = User::factory()->create();

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role->value,
        'suspended' => $suspended,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function maDonorOnly(): User
{
    $user = User::factory()->create();
    DonorAccount::factory()->create(['user_id' => $user->id]);

    return $user->fresh();
}

function maDonorRecord(): User
{
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);

    return $user->fresh();
}

function maAppAdminToo(User $user): User
{
    AppAdminAccount::create(['user_id' => $user->id, 'suspended' => false]);

    return $user->fresh();
}

it('lets blood bank staff see every donor, with or without Donor access, and nobody else (R1.18)', function (): void {
    $staff = maStaff($this->facility, BsfStaffRole::Staff);

    expect($this->rules->canView($staff, maDonorOnly()))->toBeTrue()
        ->and($this->rules->canView($staff, maDonorRecord()))->toBeTrue()
        ->and($this->rules->canView($staff, User::factory()->create()))->toBeFalse()
        ->and($this->rules->canView($staff, maStaff($this->facility, BsfStaffRole::Staff)))->toBeFalse();
});

it('keeps donors from blood stations entirely, and lets a station administrator see only their own staff (R1.18, R4.4)', function (): void {
    $stationStaff = maStaff($this->station, BsfStaffRole::Staff);
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);

    expect($this->rules->canView($stationStaff, maDonorOnly()))->toBeFalse()
        ->and($this->rules->canView($stationStaff, maStaff($this->station, BsfStaffRole::Staff)))->toBeFalse()
        ->and($this->rules->canView($stationAdmin, maDonorOnly()))->toBeFalse()
        ->and($this->rules->canView($stationAdmin, maDonorRecord()))->toBeFalse()
        ->and($this->rules->canView($stationAdmin, maStaff($this->station, BsfStaffRole::Staff)))->toBeTrue()
        ->and($this->rules->canView($stationAdmin, maStaff($this->facility, BsfStaffRole::Staff)))->toBeFalse();
});

it('lets a facility administrator see their own facility staff but not another facility (R1.18)', function (): void {
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);

    expect($this->rules->canView($admin, maStaff($this->facility, BsfStaffRole::Staff)))->toBeTrue()
        ->and($this->rules->canView($admin, maStaff($this->other, BsfStaffRole::Staff)))->toBeFalse()
        ->and($this->rules->canView($admin, maDonorOnly()))->toBeTrue();
});

it('shows a donor who also works at a blood station to a blood bank, and an app admin at the facility to its administrator (R1.18)', function (): void {
    $bankStaff = maStaff($this->facility, BsfStaffRole::Staff);
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);

    $stationDonor = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $stationDonor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);

    $adminAtFacility = maAppAdminToo(maStaff($this->facility, BsfStaffRole::Staff));

    expect($this->rules->canView($bankStaff, $stationDonor->fresh()))->toBeTrue()
        ->and($this->rules->canView($admin, $adminAtFacility))->toBeTrue()
        ->and($this->rules->canView($bankStaff, $adminAtFacility))->toBeFalse();
});

it('gives an app admin everyone and a suspended actor no one (R1.18)', function (): void {
    $appAdmin = User::factory()->withAppAdmin()->create();
    $suspended = maStaff($this->facility, BsfStaffRole::Administrator, suspended: true);

    expect($this->rules->canView($appAdmin, User::factory()->create()))->toBeTrue()
        ->and($this->rules->canView($suspended, maDonorOnly()))->toBeFalse()
        ->and($this->rules->canManage($suspended, maDonorOnly()))->toBeFalse();
});

it('lets a blood bank change a donor profile and contacts even when the donor works elsewhere, but never an app admin (R1.18)', function (): void {
    $staff = maStaff($this->facility, BsfStaffRole::Staff);
    $appAdmin = User::factory()->withAppAdmin()->create();

    $stationDonor = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $stationDonor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'ADMINISTRATOR', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $adminDonor = maAppAdminToo(maDonorOnly());

    expect($this->rules->canManage($staff, maDonorOnly()))->toBeTrue()
        ->and($this->rules->canManage($staff, $stationDonor->fresh()))->toBeTrue()
        ->and($this->rules->canManage($staff, $adminDonor))->toBeFalse()
        ->and($this->rules->canManage($appAdmin, $adminDonor))->toBeTrue();
});

it('lets an administrator change the profile and contacts of their own staff, unless the person is also a donor or an app admin (R1.18)', function (): void {
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);
    $own = maStaff($this->station, BsfStaffRole::Staff);
    $alsoDonor = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $alsoDonor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $alsoAppAdmin = maAppAdminToo(maStaff($this->station, BsfStaffRole::Staff));

    expect($this->rules->canManage($stationAdmin, $own))->toBeTrue()
        ->and($this->rules->canManage($stationAdmin, $alsoDonor->fresh()))->toBeFalse()
        ->and($this->rules->canManage($stationAdmin, $alsoAppAdmin))->toBeFalse()
        ->and($this->rules->canManage($stationAdmin, maStaff($this->facility, BsfStaffRole::Staff)))->toBeFalse();
});

it('offers add-access options by what the person lacks and the actor may grant (R1.18)', function (): void {
    $appAdmin = User::factory()->withAppAdmin()->create();
    $staff = maStaff($this->facility, BsfStaffRole::Staff);
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);
    $recordOnly = maDonorRecord();
    $donor = maDonorOnly();

    expect($this->rules->canAddDonor($staff, $recordOnly))->toBeTrue()
        ->and($this->rules->canAddDonor($staff, $donor))->toBeFalse()
        ->and($this->rules->canAddBsfStaff($staff, $recordOnly))->toBeFalse()
        ->and($this->rules->canAddBsfStaff($admin, $donor))->toBeTrue()
        ->and($this->rules->canAddBsfStaff($admin, maAppAdminToo(maDonorOnly())))->toBeFalse()
        ->and($this->rules->canAddDonor($stationAdmin, $recordOnly))->toBeFalse()
        ->and($this->rules->canAddAppAdmin($admin, $donor))->toBeFalse()
        ->and($this->rules->canAddAppAdmin($appAdmin, $donor))->toBeTrue();
});

it('leaves suspending donors to blood bank administrators, not plain staff or blood stations (R1.18)', function (): void {
    $appAdmin = User::factory()->withAppAdmin()->create();
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);
    $staff = maStaff($this->facility, BsfStaffRole::Staff);
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);
    $donor = maDonorOnly();

    expect($this->rules->canManageDonorAccess($appAdmin, $donor))->toBeTrue()
        ->and($this->rules->canManageDonorAccess($admin, $donor))->toBeTrue()
        ->and($this->rules->canManageDonorAccess($staff, $donor))->toBeFalse()
        ->and($this->rules->canManageDonorAccess($stationAdmin, $donor))->toBeFalse();
});

it('lets only a blood bank correct a profile nobody has an account on, not even an app admin (R1.18)', function (): void {
    $walkIn = Profile::factory()->create();
    Donor::factory()->create(['profile_id' => $walkIn->id]);

    expect($this->rules->canEditProfile(maStaff($this->facility, BsfStaffRole::Staff), $walkIn))->toBeTrue()
        ->and($this->rules->canEditProfile(maStaff($this->station, BsfStaffRole::Administrator), $walkIn))->toBeFalse()
        ->and($this->rules->canEditProfile(User::factory()->withAppAdmin()->create(), $walkIn))->toBeFalse();
});

it('keeps verified-contact release with app admins, and profile blocking with them and blood bank administrators (R1.18, R1.12, R2.2)', function (): void {
    $appAdmin = User::factory()->withAppAdmin()->create();
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);
    $staff = maStaff($this->facility, BsfStaffRole::Staff);
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);
    $holder = maDonorOnly();
    $walkIn = tap(Profile::factory()->create(), fn ($p) => Donor::factory()->create(['profile_id' => $p->id]));
    $appAdminHolder = maAppAdminToo(maDonorOnly());
    $staffOnly = maStaff($this->other, BsfStaffRole::Staff);

    expect($this->rules->canRevokeContact($appAdmin))->toBeTrue()
        ->and($this->rules->canRevokeContact($admin))->toBeFalse()
        // An app admin blocks anyone with an account, and does not reach one with none.
        ->and($this->rules->canBlockProfile($appAdmin, $holder->profile))->toBeTrue()
        ->and($this->rules->canBlockProfile($appAdmin, $walkIn))->toBeFalse()
        // A blood bank administrator blocks any donor, but not someone holding App Administrator access.
        ->and($this->rules->canBlockProfile($admin, $holder->profile))->toBeTrue()
        ->and($this->rules->canBlockProfile($admin, $walkIn))->toBeTrue()
        ->and($this->rules->canBlockProfile($admin, $appAdminHolder->profile))->toBeFalse()
        ->and($this->rules->canBlockProfile($admin, $staffOnly->profile))->toBeFalse() // another facility's staff
        // Plain bank staff and station administrators block no one.
        ->and($this->rules->canBlockProfile($staff, $holder->profile))->toBeFalse()
        ->and($this->rules->canBlockProfile($stationAdmin, $holder->profile))->toBeFalse();
});

it('reaches people with no account the way it reaches people with one: blood banks see every donor, nobody else sees them, an app admin included (R1.18)', function (): void {
    $walkInDonor = Profile::factory()->create();
    Donor::factory()->create(['profile_id' => $walkInDonor->id]);
    $noDonorRecord = Profile::factory()->create();

    $bank = maStaff($this->facility, BsfStaffRole::Staff);
    $bankAdmin = maStaff($this->facility, BsfStaffRole::Administrator);
    $station = maStaff($this->station, BsfStaffRole::Administrator);

    expect($this->rules->canViewProfile($bank, $walkInDonor))->toBeTrue()
        ->and($this->rules->canViewProfile($bankAdmin, $walkInDonor))->toBeTrue()
        ->and($this->rules->canViewProfile($station, $walkInDonor))->toBeFalse()
        ->and($this->rules->canViewProfile($bank, $noDonorRecord))->toBeFalse()
        ->and($this->rules->canViewProfile(User::factory()->withAppAdmin()->create(), $walkInDonor))->toBeFalse()
        ->and($this->rules->canViewProfile(User::factory()->withAppAdmin()->create(), $noDonorRecord))->toBeFalse();
});

it('gives the Persons list the same answer as the reach rule for every kind of person and actor (R1.18)', function (): void {
    $people = [
        'donor account' => maDonorOnly()->profile,
        'donor record, with an account' => maDonorRecord()->profile,
        'own staff' => maStaff($this->facility, BsfStaffRole::Staff)->profile,
        'station staff' => maStaff($this->station, BsfStaffRole::Staff)->profile,
        'other bank staff' => maStaff($this->other, BsfStaffRole::Staff)->profile,
        'app admin at the bank' => maAppAdminToo(maStaff($this->facility, BsfStaffRole::Staff))->profile,
        'no access' => User::factory()->create()->profile,
        'walk-in donor, no account' => tap(Profile::factory()->create(), fn ($p) => Donor::factory()->create(['profile_id' => $p->id])),
        'no account, no donor record' => Profile::factory()->create(),
    ];

    $stationDonor = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $stationDonor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $people['donor at a station'] = $stationDonor->fresh()->profile;

    $actors = [
        'bank staff' => maStaff($this->facility, BsfStaffRole::Staff),
        'bank administrator' => maStaff($this->facility, BsfStaffRole::Administrator),
        'station administrator' => maStaff($this->station, BsfStaffRole::Administrator),
        'station staff' => maStaff($this->station, BsfStaffRole::Staff),
        'suspended administrator' => maStaff($this->facility, BsfStaffRole::Administrator, suspended: true),
        'app admin' => User::factory()->withAppAdmin()->create(),
    ];

    foreach ($actors as $actorLabel => $actor) {
        $listed = $this->rules->scopeProfilesTo(Profile::query(), $actor)->pluck('profiles.id')->all();

        foreach ($people as $label => $profile) {
            expect(in_array($profile->id, $listed, true))->toBe($this->rules->canViewProfile($actor, $profile), "{$actorLabel}: list and rule disagree for {$label}");
        }
    }
});

it('shows a blocked person to whoever may lift the block: an app admin (with an account), a blood bank administrator (a donor or their own staff), nobody else (R1.18, R2.2)', function (): void {
    $blockedDonor = maDonorOnly();
    $blockedDonor->profile->update(['block_status' => 'BLOCKED']);
    $noAccount = Profile::factory()->create(['block_status' => 'BLOCKED']);
    Donor::factory()->create(['profile_id' => $noAccount->id]);
    $ownStaff = maStaff($this->facility, BsfStaffRole::Staff);
    $ownStaff->profile->update(['block_status' => 'BLOCKED']);

    $appAdmin = User::factory()->withAppAdmin()->create();
    $bank = maStaff($this->facility, BsfStaffRole::Staff);
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);

    $seen = fn (User $actor): array => collect([$blockedDonor->profile->fresh(), $noAccount->fresh(), $ownStaff->profile->fresh()])
        ->map(fn (Profile $profile): bool => $this->rules->canViewProfile($actor, $profile))->all();
    $listed = fn (User $actor): array => $this->rules->scopeProfilesTo(Profile::query(), $actor)->pluck('profiles.id')->all();

    // [donor with an account, donor with none, a bank's own non-donor staff]
    expect($seen($appAdmin))->toBe([true, false, true])
        ->and($seen($admin))->toBe([true, true, true])
        ->and($seen($bank))->toBe([false, false, false])
        ->and($seen($stationAdmin))->toBe([false, false, false]);

    expect($listed($admin))->toContain($blockedDonor->profile_id, $noAccount->id, $ownStaff->profile_id)
        ->and($listed($bank))->not->toContain($blockedDonor->profile_id, $noAccount->id);
});

it('lets a blood bank administrator see and lift a blocked donor whatever else they hold, but not block an App Administrator holder or another facility\'s staff (R2.2)', function (): void {
    $admin = maStaff($this->facility, BsfStaffRole::Administrator);
    $staff = maStaff($this->facility, BsfStaffRole::Staff);

    $appAdminDonor = maAppAdminToo(maDonorOnly());
    $elsewhere = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $elsewhere->id, 'bsf_verified_id' => $this->other->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);

    $ownStaffDonor = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $ownStaffDonor->id, 'bsf_verified_id' => $this->facility->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);

    // Not blocked yet: a block suspends every access, so neither App Administrator nor another facility's staff access is theirs to suspend.
    expect($this->rules->canBlockProfile($admin, $elsewhere->fresh()->profile))->toBeFalse()
        ->and($this->rules->canBlockProfile($admin, $appAdminDonor->profile))->toBeFalse()
        ->and($this->rules->canBlockProfile($admin, $ownStaffDonor->fresh()->profile))->toBeTrue();

    foreach ([$appAdminDonor, $elsewhere] as $user) {
        $user->profile->update(['block_status' => 'BLOCKED']);
    }

    $listed = $this->rules->scopeProfilesTo(Profile::query(), $admin)->pluck('profiles.id')->all();

    foreach ([$appAdminDonor, $elsewhere] as $user) {
        $profile = $user->profile->fresh();

        expect($this->rules->canViewProfile($admin, $profile))->toBeTrue()
            ->and($this->rules->canLiftBlock($admin, $profile))->toBeTrue()
            ->and($this->rules->canViewProfile($staff, $profile))->toBeFalse()
            ->and($listed)->toContain($profile->id);
    }
});

it('lets a facility administrator block and lift their own staff, even a donor, but not themselves or another facility\'s staff (R2.2)', function (): void {
    $stationAdmin = maStaff($this->station, BsfStaffRole::Administrator);
    $staffDonor = maDonorOnly();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $staffDonor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $colleague = maStaff($this->station, BsfStaffRole::Staff);
    $other = maStaff($this->facility, BsfStaffRole::Staff);
    $plainDonor = maDonorOnly();

    expect($this->rules->canBlockProfile($stationAdmin, $colleague->profile))->toBeTrue()
        ->and($this->rules->canBlockProfile($stationAdmin, $staffDonor->fresh()->profile))->toBeTrue()
        ->and($this->rules->canBlockProfile($stationAdmin, $stationAdmin->profile))->toBeFalse()
        ->and($this->rules->canBlockProfile($stationAdmin, $other->profile))->toBeFalse()
        ->and($this->rules->canBlockProfile($stationAdmin, $plainDonor->profile))->toBeFalse();

    foreach ([$colleague, $staffDonor->fresh()] as $user) {
        $user->profile->update(['block_status' => 'BLOCKED']);
    }

    $listed = $this->rules->scopeProfilesTo(Profile::query(), $stationAdmin)->pluck('profiles.id')->all();

    expect($this->rules->canLiftBlock($stationAdmin, $colleague->profile->fresh()))->toBeTrue()
        ->and($this->rules->canViewProfile($stationAdmin, $colleague->profile->fresh()))->toBeTrue()
        ->and($listed)->toContain($colleague->profile_id, $staffDonor->profile_id)
        ->and($this->rules->canLiftBlock(maStaff($this->station, BsfStaffRole::Staff), $colleague->profile->fresh()))->toBeFalse();
});
