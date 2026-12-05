<?php

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Policies\BsfVerifiedPolicy;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function makeProfileTenant(string $displayName = 'Ormoc Blood Bank'): BsfVerified
{

    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ])->fresh();
}

function makeFacilityStaff(User $user, BsfVerified $tenant, string $role, bool $suspended = false): BsfStaffAccount
{
    return BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $tenant->id,
        'role' => $role,
        'suspended' => $suspended,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function signInProfileAdministrator(BsfVerified $tenant): User
{
    $user = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    makeFacilityStaff($user, $tenant, BsfStaffRole::Administrator->value);
    Auth::guard('facility')->login($user);
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    return $user;
}

function trustProfileDevice(User $user): string
{
    $deviceId = (string) Str::uuid();

    UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'label' => 'Chrome on Windows',
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);

    return $deviceId;
}

it('does not expose the facility profile page to a plain staff member', function (): void {
    $tenant = makeProfileTenant();
    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    makeFacilityStaff($staff, $tenant, BsfStaffRole::Staff->value);
    $deviceId = trustProfileDevice($staff);

    Auth::guard('facility')->login($staff);

    $this->withCookie('device_id', $deviceId)->get(route('filament.facility.tenant.profile', ['tenant' => $tenant]))->assertNotFound();
});

it('lets a facility administrator load the facility profile page', function (): void {
    $tenant = makeProfileTenant();
    $admin = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    makeFacilityStaff($admin, $tenant, BsfStaffRole::Administrator->value);
    $deviceId = trustProfileDevice($admin);

    Auth::guard('facility')->login($admin);

    $this->withCookie('device_id', $deviceId)->get(route('filament.facility.tenant.profile', ['tenant' => $tenant]))->assertOk();
});

it('rejects a profile update when the base record version is stale', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    $tenant->bsf->update(['version' => 2]);

    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    expect(fn () => $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'New Name',
        'base_version' => 1,
        'verified_version' => 1,
    ]))->toThrow(ValidationException::class);
});

it('rejects a profile update when the verified version is stale', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    $tenant->update(['version' => 2]);

    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    expect(fn () => $method->invoke(new EditFacilityProfile, $tenant, [
        'display_name' => 'New Display',
        'base_version' => 1,
        'verified_version' => 1,
    ]))->toThrow(ValidationException::class);
});

it('records FACILITY_UPDATED with only changed fields and bumps both versions', function (): void {
    $admin = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    $tenant = makeProfileTenant();
    makeFacilityStaff($admin, $tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($admin);
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');
    $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Ormoc Regional Blood Bank',
        'display_name' => 'Ormoc Regional Blood Bank',
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_UPDATED'))
        ->firstOrFail();

    expect($audit->subject_type)->toBe('blood_service_facilities')
        ->and($audit->subject_id)->toBe($tenant->bsf_id)
        ->and(array_keys($audit->details['changes']))->toBe(['full_name', 'display_name'])
        ->and($audit->actor_role->value)->toBe(AccountRole::BloodBankAdministrator->value)
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($tenant->fresh()->version)->toBe(2)
        ->and($tenant->bsf->fresh()->version)->toBe(2);
});

it('does not record FACILITY_UPDATED when a profile edit changes nothing', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);

    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');
    $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Ormoc Blood Bank',
        'display_name' => 'Ormoc Blood Bank',
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    expect(Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_UPDATED'))
        ->count())->toBe(0);
});

it('rejects status changes through the facility profile without writes or audits', function (bool $alsoAppAdmin): void {
    $tenant = makeProfileTenant();
    $admin = signInProfileAdministrator($tenant);

    if ($alsoAppAdmin) {
        // A user who is *also* an app admin must still be refused here - the
        // check is on the facility role, not on holding an admin account.
        $adminAccountId = (string) Str::uuid();

        AppAdminAccount::create([
            'id' => $adminAccountId,
            'user_id' => $admin->id,
            'suspended' => false,
            'created_by' => $adminAccountId,
            'updated_by' => $adminAccountId,
        ]);
    }

    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    expect(fn () => $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Changed Name',
        'status' => BsfStatus::Suspended->value,
        'base_version' => 1,
        'verified_version' => 1,
    ]))->toThrow(AuthorizationException::class);

    $this->assertDatabaseHas('bsf_verified', [
        'id' => $tenant->id,
        'status' => BsfStatus::Active->value,
        'version' => 1,
    ]);
    $this->assertDatabaseHas('blood_service_facilities', [
        'id' => $tenant->bsf_id,
        'full_name' => 'Ormoc Blood Bank',
        'version' => 1,
    ]);
    $this->assertDatabaseCount('audits', 0);
})->with([false, true]);

it('allows an unchanged status during a legitimate facility profile update', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Ormoc Blood Bank',
        'display_name' => 'Updated Display Name',
        'status' => BsfStatus::Active,
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    $this->assertDatabaseHas('bsf_verified', [
        'id' => $tenant->id,
        'status' => BsfStatus::Active->value,
        'version' => 2,
    ]);
    // R3.2: the name is stored once, on the shared facility row.
    $this->assertDatabaseHas('blood_service_facilities', [
        'id' => $tenant->bsf_id,
        'display_name' => 'Updated Display Name',
    ]);
    expect(array_keys(Audit::query()->sole()->details['changes']))->toBe(['display_name']);
});

it('regenerates the tenant slug when the facility name changes', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Ormoc Blood Bank',
        'display_name' => 'Ormoc Regional Blood Bank',
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    expect($tenant->fresh()->slug)->toBe('ormoc-regional-blood-bank')
        ->and(BsfVerified::query()->where('slug', 'ormoc-blood-bank')->count())->toBe(0);
});

it('keeps the tenant slug stable when the facility name is unchanged', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Ormoc Blood Bank',
        'display_name' => 'Ormoc Blood Bank',
        'status' => BsfStatus::Active,
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    expect($tenant->fresh()->slug)->toBe('ormoc-blood-bank');
});

it('disambiguates a regenerated tenant slug from an existing one', function (): void {
    // Another facility already holds the slug the new name would produce.
    // (A different name that slugs the same also has the same name key, which
    // R3.2 now refuses, so the slug is set directly.)
    $first = makeProfileTenant('Leyte Regional Blood Bank');
    $first->forceFill(['slug' => 'ormoc-blood-bank'])->saveQuietly();
    $second = makeProfileTenant('Ormoc Blood Bank - Leyte');
    signInProfileAdministrator($second);
    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    $method->invoke(new EditFacilityProfile, $second, [
        'full_name' => 'Ormoc Blood Bank - Leyte',
        'display_name' => 'Ormoc Blood Bank',
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    expect($second->fresh()->slug)->toBe('ormoc-blood-bank-2');
});

it('mounts the slug-changed modal when the URL asks for the action', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    Filament::setTenant($tenant);

    Livewire::test(EditFacilityProfile::class)
        ->set('defaultAction', 'slugChanged')
        ->mountAction('slugChanged')
        ->assertActionMounted('slugChanged')
        ->assertMountedActionModalSee('Your facility URL has changed')
        ->assertMountedActionModalSee('/facility/ormoc-blood-bank');
});

it('does not expose the slug-changed action without the URL parameter', function (): void {
    $tenant = makeProfileTenant();
    signInProfileAdministrator($tenant);
    Filament::setTenant($tenant);

    Livewire::test(EditFacilityProfile::class)
        ->assertActionHidden('slugChanged');
});

it('rechecks the administrator role before persisting profile changes', function (): void {
    $tenant = makeProfileTenant();
    $admin = signInProfileAdministrator($tenant);
    $account = $admin->bsfStaffAccount;
    BsfStaffAccount::query()->whereKey($account->id)->update(['role' => BsfStaffRole::Staff->value]);
    $method = new ReflectionMethod(EditFacilityProfile::class, 'handleRecordUpdate');

    expect(fn () => $method->invoke(new EditFacilityProfile, $tenant, [
        'full_name' => 'Changed Name',
        'base_version' => 1,
        'verified_version' => 1,
    ]))->toThrow(AuthorizationException::class);

    $this->assertDatabaseHas('blood_service_facilities', ['id' => $tenant->bsf_id, 'full_name' => 'Ormoc Blood Bank', 'version' => 1]);
    $this->assertDatabaseHas('bsf_verified', ['id' => $tenant->id, 'version' => 1]);
    $this->assertDatabaseCount('audits', 0);
});

it('authorizes profile status only when it is unchanged', function (mixed $status, bool $allowed): void {
    $tenant = makeProfileTenant();
    $admin = signInProfileAdministrator($tenant);

    expect((new BsfVerifiedPolicy)->updateFacilityProfile($admin, $tenant, ['status' => $status]))->toBe($allowed);
})->with([
    'active string' => [BsfStatus::Active->value, true],
    'active enum' => [BsfStatus::Active, true],
    'suspended' => [BsfStatus::Suspended->value, false],
    'decommissioned' => [BsfStatus::Decommissioned, false],
    'null' => [null, false],
]);

it('keeps app-admin update authority separate from facility profile authority', function (): void {
    $tenant = makeProfileTenant();
    // A facility STAFF account and explicitly *not* an app admin (the factory
    // mints an admin only on request), so neither update path is open to them.
    $user = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    makeFacilityStaff($user, $tenant, BsfStaffRole::Staff->value);
    $policy = new BsfVerifiedPolicy;

    expect($policy->update($user, $tenant))->toBeFalse();
    expect($policy->updateFacilityProfile($user, $tenant))->toBeFalse();

    Auth::guard('facility')->login($user);
    $this->withCookie('device_id', trustProfileDevice($user))
        ->get(route('filament.facility.tenant.profile', ['tenant' => $tenant]))
        ->assertNotFound();
});

it('allows only the same-facility non-suspended administrator to update an active facility', function (): void {
    $tenantA = makeProfileTenant('Facility A');
    $tenantB = makeProfileTenant('Facility B');

    $adminA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    $adminB = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    $staffA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    $suspendedAdminA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);

    makeFacilityStaff($adminA, $tenantA, BsfStaffRole::Administrator->value);
    makeFacilityStaff($adminB, $tenantB, BsfStaffRole::Administrator->value);
    makeFacilityStaff($staffA, $tenantA, BsfStaffRole::Staff->value);
    makeFacilityStaff($suspendedAdminA, $tenantA, BsfStaffRole::Administrator->value, suspended: true);

    $policy = new BsfVerifiedPolicy;

    expect($policy->update($adminA, $tenantA))->toBeTrue()
        ->and($policy->update($adminB, $tenantA))->toBeFalse()
        ->and($policy->update($staffA, $tenantA))->toBeFalse()
        ->and($policy->update($suspendedAdminA, $tenantA))->toBeFalse()
        ->and($policy->update($adminA, $tenantB))->toBeFalse();

    Auth::guard('facility')->login($adminA);
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    $tenantA->update(['status' => BsfStatus::Suspended]);

    expect($policy->update($adminA, $tenantA))->toBeFalse();
});

it('does not let a facility administrator remove the facility\'s logo from its profile (R3.1, B65)', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('bsf/logos/has-one.png', 'x');
    $tenant = makeProfileTenant();
    BsfVerified::query()->whereKey($tenant->getKey())->update(['logo_img' => 'bsf/logos/has-one.png']);
    $tenant = $tenant->fresh();
    signInProfileAdministrator($tenant);
    Filament::setTenant($tenant);

    Livewire::test(EditFacilityProfile::class)
        ->fillForm(['logo_img' => null])
        ->call('save')
        ->assertHasFormErrors(['logo_img' => 'required']);

    expect($tenant->fresh()->logo_img)->toBe('bsf/logos/has-one.png');
});
