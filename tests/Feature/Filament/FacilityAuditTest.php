<?php

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Resources\Audits\FacilityAuditResource;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\AuditService;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function makeAuditTenant(string $displayName = 'Ormoc Blood Bank'): BsfVerified
{

    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ])->fresh();
}

function makeAuditStaff(User $user, BsfVerified $tenant, string $role): BsfStaffAccount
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

function auditFor(User $actor, string $code, ?string $subjectType = null, ?int $subjectId = null): Audit
{
    return app(AuditService::class)->record(
        code: $code,
        subjectType: $subjectType,
        subjectId: $subjectId,
        description: 'test event',
        details: ['test' => true],
        actor: $actor,
        actorRole: AccountRole::BloodBankAdministrator->value,
    );
}

function visibleAuditIdsFor(User $user): array
{
    Auth::guard('facility')->login($user);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($user->bsfStaffAccount->bsfVerified);

    return FacilityAuditResource::getEloquentQuery()
        ->pluck('audits.id')
        ->map(fn (int $id): int => $id)
        ->all();
}

it('is not accessible to a user without a staff account', function (): void {
    $tenant = makeAuditTenant();
    $plainUser = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);

    Auth::guard('facility')->login($plainUser);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);

    expect(FacilityAuditResource::canViewAny())->toBeFalse();
});

it('is accessible to any facility staff member', function (): void {
    $tenant = makeAuditTenant();
    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeAuditStaff($staff, $tenant, BsfStaffRole::Staff->value);

    Auth::guard('facility')->login($staff);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);

    expect(FacilityAuditResource::canViewAny())->toBeTrue();
});

it('shows a facility administrator events about their own facility', function (): void {
    $tenantA = makeAuditTenant('Facility A');
    $adminA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeAuditStaff($adminA, $tenantA, BsfStaffRole::Administrator->value);

    $updateA = auditFor($adminA, 'FACILITY_UPDATED', 'bsf_verified', $tenantA->id);
    $updateABase = auditFor($adminA, 'FACILITY_CREATED', 'blood_service_facilities', $tenantA->bsf_id);

    expect(visibleAuditIdsFor($adminA))->toContain($updateA->id, $updateABase->id);
});

it('hides a facility administrator events about another facility', function (): void {
    $tenantA = makeAuditTenant('Facility A');
    $tenantB = makeAuditTenant('Facility B');
    $adminA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $adminB = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeAuditStaff($adminA, $tenantA, BsfStaffRole::Administrator->value);
    makeAuditStaff($adminB, $tenantB, BsfStaffRole::Administrator->value);

    $updateB = auditFor($adminB, 'FACILITY_UPDATED', 'bsf_verified', $tenantB->id);

    expect(visibleAuditIdsFor($adminA))->not->toContain($updateB->id);
});

it('shows a plain staff member only the events they performed or that concern them', function (): void {
    $tenantA = makeAuditTenant('Facility A');
    $adminA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeAuditStaff($adminA, $tenantA, BsfStaffRole::Administrator->value);
    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeAuditStaff($staff, $tenantA, BsfStaffRole::Staff->value);

    $performed = auditFor($staff, 'FACILITY_UPDATED', 'bsf_verified', $tenantA->id);
    $concerned = auditFor($adminA, 'BSF_STAFF_ACCOUNT_CREATED', 'users', $staff->id);
    $facilityLevel = auditFor($adminA, 'FACILITY_UPDATED', 'bsf_verified', $tenantA->id);
    $colleagueConcern = auditFor($adminA, 'BSF_STAFF_ACCOUNT_CREATED', 'users', $adminA->id);

    $visible = visibleAuditIdsFor($staff);

    expect($visible)->toContain($performed->id, $concerned->id)
        ->and($visible)->not->toContain($facilityLevel->id, $colleagueConcern->id);
});
