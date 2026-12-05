<?php

use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Str;

function createStaffFacility(string $displayName = 'Ormoc Blood Bank', string $status = 'ACTIVE'): BsfVerified
{
    $verified = BsfVerified::factory()->create([
        'kind' => 'BLOOD_STATION',
        'status' => $status,
        'display_name' => $displayName,
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);

    return $verified->fresh();
}

function createFacilityStaff(BsfVerified $facility): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => 'STAFF',
        'suspended' => false,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function claimStaffEmail(User $user, string $email): void
{
    Contact::create([
        'contact' => $email,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
    ]);
}

it('renders the facility staff login page', function (): void {
    $this->get('/facility/login')->assertOk();
});

it('authenticates an active staff member using an email contact', function (): void {
    $staff = createFacilityStaff(createStaffFacility());
    claimStaffEmail($staff, 'staff@example.com');

    $provider = app('auth')->createUserProvider('bsf-staff');
    $authenticated = $provider->retrieveByCredentials(['email' => 'staff@example.com']);

    expect($authenticated)->toBeInstanceOf(User::class)
        ->and($provider->validateCredentials($authenticated, ['password' => 'password']))->toBeTrue();
});

it('rejects a wrong password', function (): void {
    $staff = createFacilityStaff(createStaffFacility());
    claimStaffEmail($staff, 'staff@example.com');

    $provider = app('auth')->createUserProvider('bsf-staff');
    $authenticated = $provider->retrieveByCredentials(['email' => 'staff@example.com']);

    expect($provider->validateCredentials($authenticated, ['password' => 'not-the-password']))->toBeFalse();
});

it('rejects users who hold no staff account', function (): void {
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);
    claimStaffEmail($user, 'stranger@example.com');

    $provider = app('auth')->createUserProvider('bsf-staff');

    expect($provider->retrieveByCredentials(['email' => 'stranger@example.com']))->toBeNull();
});

it('rejects suspended staff members', function (): void {
    $staff = createFacilityStaff(createStaffFacility());
    claimStaffEmail($staff, 'staff@example.com');
    $staff->bsfStaffAccount->update(['suspended' => true]);
    $staff->unsetRelation('bsfStaffAccount');

    $provider = app('auth')->createUserProvider('bsf-staff');

    expect($provider->retrieveByCredentials(['email' => 'staff@example.com']))->toBeNull()
        ->and($provider->retrieveById($staff->id))->toBeInstanceOf(User::class);
});

it('rejects staff members of a suspended or decommissioned facility', function (): void {
    $staffCases = [
        'staff@suspended.test' => ['Suspended Blood Bank', 'SUSPENDED'],
        'staff@decommissioned.test' => ['Decommissioned Blood Bank', 'DECOMMISSIONED'],
    ];

    foreach ($staffCases as $email => [$displayName, $status]) {
        $staff = createFacilityStaff(createStaffFacility($displayName, $status));
        claimStaffEmail($staff, $email);

        $provider = app('auth')->createUserProvider('bsf-staff');

        expect($provider->retrieveByCredentials(['email' => $email]))->toBeNull();
    }
});

it('returns the staff member when authenticated by id', function (): void {
    $staff = createFacilityStaff(createStaffFacility());

    $provider = app('auth')->createUserProvider('bsf-staff');

    expect($provider->retrieveById($staff->id))->toBeInstanceOf(User::class);
});
