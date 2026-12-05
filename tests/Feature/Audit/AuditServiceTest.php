<?php

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\AuditService;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function makeAppAdmin(): User
{
    // withAppAdmin() is what the name promises: without it there is no
    // app_admin_accounts row, so AuditService resolves the actor to ALL.
    return User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
    ]);
}

function makeFacility(string $displayName): BsfVerified
{
    // No caller-supplied bsf_id: BsfVerifiedFactory creates the backing
    // blood_service_facilities row, and naming an id here instead left the FK
    // pointing at a row that never existed.
    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ]);
}

function makeStaff(User $user, BsfVerified $facility, string $role = 'STAFF'): void
{
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role,
        'suspended' => false,
    ]);
}

it('records an event with the authenticated app admin as the actor', function (): void {
    $admin = makeAppAdmin();
    $this->actingAs($admin);

    $audit = app(AuditService::class)->record(
        code: 'FACILITY_UPDATED',
        subjectType: 'blood_service_facilities',
        subjectId: 1,
        description: 'Updated facility',
        details: ['changes' => ['display_name' => ['A', 'B']]],
    );

    expect($audit->actor_id)->toBe($admin->id)
        ->and($audit->actor_role)->toBe(AccountRole::AppAdministrator)
        ->and($audit->is_system)->toBeFalse()
        ->and($audit->action->code)->toBe('FACILITY_UPDATED')
        ->and($audit->subject_type)->toBe('blood_service_facilities')
        ->and($audit->subject_id)->toBe(1)
        ->and($audit->details)->toBe(['changes' => ['display_name' => ['A', 'B']]]);
});

it('leaves the actor blank on system-triggered events', function (): void {
    $audit = app(AuditService::class)->record(
        code: 'FACILITY_UPDATED',
        subjectType: 'blood_service_facilities',
        subjectId: 1,
        description: 'System update',
        isSystem: true,
    );

    expect($audit->is_system)->toBeTrue()
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->actor_role)->toBeNull();
});

it('uses the supplied actor role over the resolved one', function (): void {
    $audit = app(AuditService::class)->record(
        code: 'FACILITY_UPDATED',
        subjectType: 'blood_service_facilities',
        subjectId: 1,
        actorRole: 'BLOOD_BANK_ADMINISTRATOR',
    );

    expect($audit->actor_role)->toBe(AccountRole::BloodBankAdministrator);
});

it('throws when the action code is not seeded', function (): void {
    expect(fn () => app(AuditService::class)->record(code: 'NOT_A_REAL_CODE'))
        ->toThrow(RuntimeException::class, 'Unknown audit action code [NOT_A_REAL_CODE].');
});

it('lets app admins see every audit row', function (): void {
    $admin = makeAppAdmin();
    $alpha = makeFacility('Alpha BSF');
    $beta = makeFacility('Beta BSF');

    $service = app(AuditService::class);
    $service->record(code: 'FACILITY_SUSPENDED', subjectType: 'blood_service_facilities', subjectId: $alpha->bsf_id);
    $service->record(code: 'FACILITY_DECOMMISSIONED', subjectType: 'blood_service_facilities', subjectId: $beta->bsf_id);

    expect(Audit::query()->visibleTo($admin)->count())->toBe(2);
});

it('lets an actor see the rows they performed', function (): void {
    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $alpha = makeFacility('Alpha BSF');
    makeStaff($staff, $alpha);

    $service = app(AuditService::class);
    $service->record(isSystem: true, code: 'FACILITY_UPDATED', subjectType: 'blood_service_facilities', subjectId: $alpha->bsf_id);
    $this->actingAs($staff);
    $service->record(code: 'BSF_STAFF_ROLE_CHANGED', subjectType: 'users', subjectId: $staff->id);

    expect(Audit::query()->visibleTo($staff)->count())->toBe(1)
        ->and(Audit::query()->visibleTo($staff)->where('subject_type', 'users')->exists())->toBeTrue();
});

it('lets a subject see the rows about their own account', function (): void {
    $user = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $other = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);

    $service = app(AuditService::class);
    $service->record(isSystem: true, code: 'PROFILE_BLOCKED', subjectType: 'users', subjectId: $user->id);
    $service->record(isSystem: true, code: 'PROFILE_BLOCKED', subjectType: 'users', subjectId: $other->id);

    expect(Audit::query()->visibleTo($user)->count())->toBe(1)
        ->and(Audit::query()->visibleTo($user)->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('lets a facility administrator see their own facility-as-subject rows only', function (): void {
    $admin = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $alpha = makeFacility('Alpha BSF');
    $beta = makeFacility('Beta BSF');
    makeStaff($admin, $alpha, 'ADMINISTRATOR');

    $colleague = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    makeStaff($colleague, $alpha);

    $service = app(AuditService::class);
    $service->record(isSystem: true, code: 'FACILITY_UPDATED', subjectType: 'blood_service_facilities', subjectId: $alpha->bsf_id);
    $service->record(isSystem: true, code: 'FACILITY_UPDATED', subjectType: 'blood_service_facilities', subjectId: $beta->bsf_id);
    $service->record(isSystem: true, code: 'BSF_STAFF_ACCOUNT_SUSPENDED', subjectType: 'users', subjectId: $colleague->id);
    $service->record(isSystem: true, code: 'BSF_STAFF_ACCOUNT_SUSPENDED', subjectType: 'users', subjectId: $admin->id);

    expect(Audit::query()->visibleTo($admin)->count())->toBe(2)
        ->and(Audit::query()->visibleTo($admin)->where('subject_type', 'blood_service_facilities')->where('subject_id', $alpha->bsf_id)->exists())->toBeTrue()
        ->and(Audit::query()->visibleTo($admin)->where('subject_type', 'blood_service_facilities')->where('subject_id', $beta->bsf_id)->exists())->toBeFalse()
        ->and(Audit::query()->visibleTo($admin)->where('subject_type', 'users')->where('subject_id', $colleague->id)->exists())->toBeFalse()
        ->and(Audit::query()->visibleTo($admin)->where('subject_type', 'users')->where('subject_id', $admin->id)->exists())->toBeTrue();
});

it('does not expose a colleague staff member account rows to non-administrators', function (): void {
    $staffA = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $staffB = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $alpha = makeFacility('Alpha BSF');
    makeStaff($staffA, $alpha);
    makeStaff($staffB, $alpha);

    $service = app(AuditService::class);
    $service->record(isSystem: true, code: 'BSF_STAFF_ACCOUNT_SUSPENDED', subjectType: 'users', subjectId: $staffB->id);
    $service->record(isSystem: true, code: 'FACILITY_UPDATED', subjectType: 'blood_service_facilities', subjectId: $alpha->bsf_id);
    $service->record(isSystem: true, code: 'BSF_STAFF_ACCOUNT_SUSPENDED', subjectType: 'users', subjectId: $staffA->id);

    expect(Audit::query()->visibleTo($staffA)->count())->toBe(1)
        ->and(Audit::query()->visibleTo($staffA)->where('subject_type', 'users')->where('subject_id', $staffA->id)->exists())->toBeTrue();
});

it('hides every audit row from users with no admin or staff account', function (): void {
    $user = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);

    app(AuditService::class)->record(code: 'FACILITY_UPDATED', subjectType: 'blood_service_facilities', subjectId: 1);

    expect(Audit::query()->visibleTo($user)->count())->toBe(0);
});

it('hides every audit row when there is no viewer', function (): void {
    app(AuditService::class)->record(code: 'FACILITY_UPDATED', subjectType: 'blood_service_facilities', subjectId: 1);

    expect(Audit::query()->visibleTo(null)->count())->toBe(0);
});
