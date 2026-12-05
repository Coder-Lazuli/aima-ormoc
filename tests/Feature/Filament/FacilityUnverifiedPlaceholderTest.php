<?php

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use App\Filament\Facility\Resources\Unverified\Pages\CreateUnverifiedFacility;
use App\Models\Audit;
use App\Models\BloodServiceFacility;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function makeUnverifiedTenant(string $displayName = 'Ormoc Blood Bank'): BsfVerified
{

    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ])->fresh();
}

function makeUnverifiedStaff(User $user, BsfVerified $tenant, string $role): BsfStaffAccount
{
    return BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $tenant->id,
        'role' => $role,
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function actAsUnverifiedFacility(User $user, BsfVerified $tenant): void
{
    Auth::guard('facility')->login($user);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);
}

it('lets a facility administrator register an unverified facility placeholder', function (): void {
    $tenant = makeUnverifiedTenant();
    $admin = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeUnverifiedStaff($admin, $tenant, BsfStaffRole::Administrator->value);

    actAsUnverifiedFacility($admin, $tenant);

    Livewire::test(CreateUnverifiedFacility::class)
        ->fillForm(['full_name' => 'New Satellite Station'])
        ->call('create')
        ->assertHasNoFormErrors();

    $unverified = BsfUnverified::where('display_name', 'New Satellite Station')->firstOrFail();
    $facility = BloodServiceFacility::where('full_name', 'New Satellite Station')->firstOrFail();

    expect($facility->created_by)->toBe($admin->id)
        ->and($facility->updated_by)->toBe($admin->id)
        ->and($unverified->bsf_id)->toBe($facility->id)
        ->and($unverified->created_by)->toBe($admin->id)
        ->and($unverified->created_at)->not->toBeNull();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_CREATED'))
        ->firstOrFail();

    expect($audit->subject_type)->toBe('blood_service_facilities')
        ->and($audit->subject_id)->toBe($facility->id)
        ->and($audit->details)->toBe(['verified' => false])
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->actor_role->value)->toBe(AccountRole::BloodBankAdministrator->value);
});

it('lets a plain facility staff member register an unverified facility placeholder', function (): void {
    $tenant = makeUnverifiedTenant();
    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeUnverifiedStaff($staff, $tenant, BsfStaffRole::Staff->value);

    actAsUnverifiedFacility($staff, $tenant);

    Livewire::test(CreateUnverifiedFacility::class)
        ->fillForm(['full_name' => 'Staff Registered Station'])
        ->call('create')
        ->assertHasNoFormErrors();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_CREATED'))
        ->firstOrFail();

    expect($audit->actor_id)->toBe($staff->id)
        ->and($audit->actor_role->value)->toBe(AccountRole::BloodBankStaff->value);
});

it('rejects a duplicate facility name', function (): void {
    $tenant = makeUnverifiedTenant();
    $admin = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeUnverifiedStaff($admin, $tenant, BsfStaffRole::Administrator->value);

    actAsUnverifiedFacility($admin, $tenant);

    Livewire::test(CreateUnverifiedFacility::class)
        ->fillForm(['full_name' => 'Ormoc Blood Bank'])
        ->call('create')
        ->assertHasFormErrors(['full_name']);

    expect(BsfUnverified::query()->count())->toBe(0);
});

it('is not accessible to a user without a staff account', function (): void {
    $tenant = makeUnverifiedTenant();
    $plainUser = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);

    Auth::guard('facility')->login($plainUser);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);

    expect(FacilityUnverifiedResource::canViewAny())->toBeFalse()
        ->and(FacilityUnverifiedResource::canCreate())->toBeFalse();
});
