<?php

use App\Actions\ChangeBsfStaffAccountStateAction;
use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Resources\Accounts\Pages\ViewFacilityAccount;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use App\Policies\BsfStaffAccountPolicy;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * R3.3 and R1.18 on the facility panel: a facility administrator manages their own facility's
 * staff from the Accounts details page, with each change audited in their role and the staff
 * member told. (This replaced the separate Staff Accounts page.)
 */
beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});

function makeStaffTenant(string $displayName = 'Ormoc Blood Bank'): BsfVerified
{
    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ])->fresh();
}

function makeStaffUser(): User
{
    return User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
}

function makeStaffAccount(User $user, BsfVerified $tenant, string $role, bool $suspended = false): BsfStaffAccount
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

function actAsFacility(User $user, BsfVerified $tenant): void
{
    Auth::guard('facility')->login($user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);
}

function staffAccessAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('staff_access', schema: 'infolist');
}

/** Change the role through the details page of the person the account belongs to. */
function changeStaffRoleOf(BsfStaffAccount $account, string $role)
{
    return Livewire::test(ViewFacilityAccount::class, ['record' => $account->user->profile_id])
        ->mountAction(staffAccessAction('changeStaffRole'))
        ->fillForm(['role' => $role])
        ->callMountedAction();
}

function roleChangeAudits(): int
{
    return Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'BSF_STAFF_ROLE_CHANGED'))->count();
}

it('lets an administrator add staff access at their own facility and records the audit (R1.18, R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    $candidate = makeStaffUser();
    Donor::factory()->create(['profile_id' => $candidate->profile_id]);

    actAsFacility($admin, $tenant);

    Livewire::test(ViewFacilityAccount::class, ['record' => $candidate->profile_id])
        ->callAction('addAccess', ['kind' => 'bsf_staff', 'bsf_role' => 'STAFF'])
        ->assertHasNoActionErrors();

    $account = BsfStaffAccount::where('user_id', $candidate->id)->first();

    expect($account)->not->toBeNull()
        ->and($account->bsf_verified_id)->toBe($tenant->id)
        ->and($account->role)->toBe(BsfStaffRole::Staff->value);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'BSF_STAFF_ACCOUNT_CREATED'))
        ->firstOrFail();

    expect($audit->subject_id)->toBe($candidate->id)
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->actor_role->value)->toBe(AccountRole::BloodBankAdministrator->value);
});

it('refuses staff access for someone who already holds a staff account at another facility (R1.18, R3.3)', function (): void {
    $tenantA = makeStaffTenant('Facility A');
    $tenantB = makeStaffTenant('Facility B');
    $adminA = makeStaffUser();
    makeStaffAccount($adminA, $tenantA, BsfStaffRole::Administrator->value);
    $taken = makeStaffUser();
    Donor::factory()->create(['profile_id' => $taken->profile_id]);
    makeStaffAccount($taken, $tenantB, BsfStaffRole::Staff->value);

    actAsFacility($adminA, $tenantA);

    // The person is shown (they are a donor), but their staff access is another facility's to manage.
    Livewire::test(ViewFacilityAccount::class, ['record' => $taken->profile_id])
        ->assertSuccessful()
        ->assertSee('Facility B')
        ->assertActionHidden(staffAccessAction('changeStaffRole'));

    expect(BsfStaffAccount::query()->where('user_id', $taken->id)->value('bsf_verified_id'))->toBe($tenantB->id);
});

it('lets an administrator change a staff member role and records the audit (R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    $colleague = makeStaffUser();
    $account = makeStaffAccount($colleague, $tenant, BsfStaffRole::Staff->value);

    actAsFacility($admin, $tenant);

    changeStaffRoleOf($account, 'ADMINISTRATOR')->assertHasNoActionErrors();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'BSF_STAFF_ROLE_CHANGED'))
        ->firstOrFail();

    $notification = Notification::query()->firstOrFail();
    $audience = NotificationAudience::query()->firstOrFail();

    expect($account->fresh()->role)->toBe(BsfStaffRole::Administrator->value)
        ->and($audit->subject_id)->toBe($colleague->id)
        ->and($audit->details['from'])->toBe(BsfStaffRole::Staff->value)
        ->and($audit->details['to'])->toBe(BsfStaffRole::Administrator->value)
        ->and($audit->actor_role->value)->toBe(AccountRole::BloodBankAdministrator->value)
        ->and($notification->type()->value('code'))->toBe('BSF_STAFF_ROLE_CHANGED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'bsf_staff_account_id' => $account->id,
            'from' => BsfStaffRole::Staff->value,
            'to' => BsfStaffRole::Administrator->value,
        ])
        ->and(NotificationAudience::query()->count())->toBe(1)
        ->and($audience->user_id)->toBe($colleague->id)
        ->and($audience->role)->toBe(AccountRole::BloodBankAdministrator);

    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id
            && $job->userId === $colleague->id
            && $job->afterCommit,
    );
});

it('does not notify when an administrator chooses the current staff role (R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    $colleague = makeStaffUser();
    $account = makeStaffAccount($colleague, $tenant, BsfStaffRole::Staff->value);

    actAsFacility($admin, $tenant);

    changeStaffRoleOf($account, BsfStaffRole::Staff->value)->assertHasNoActionErrors();

    expect(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('does not let an administrator change their own role, even with another administrator present (R1.18, R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    $selfAccount = makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    makeStaffAccount(makeStaffUser(), $tenant, BsfStaffRole::Administrator->value);

    actAsFacility($admin, $tenant);
    $action = staffAccessAction('changeStaffRole');

    Livewire::test(ViewFacilityAccount::class, ['record' => $admin->profile_id])
        ->assertActionVisible($action)
        ->assertActionDisabled($action);

    // The server refuses it too, whatever the screen offers.
    expect(fn () => app(ChangeBsfStaffAccountStateAction::class)->changeRole($selfAccount, 'STAFF', $admin))
        ->toThrow(AuthorizationException::class);

    expect($selfAccount->fresh()->role)->toBe(BsfStaffRole::Administrator->value)
        ->and(Audit::query()->count())->toBe(0);
});

it('lets an app admin demote a facility\'s only administrator from the details page (R1.18, R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $only = makeStaffUser();
    $account = makeStaffAccount($only, $tenant, BsfStaffRole::Administrator->value);
    $this->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewAccount::class, ['record' => $only->profile_id])
        ->mountAction(staffAccessAction('changeStaffRole'))
        ->fillForm(['role' => 'STAFF'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($account->fresh()->role)->toBe(BsfStaffRole::Staff->value);
});
it('allows demotion of a suspended administrator without counting them as active (R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    $colleague = makeStaffUser();
    $account = makeStaffAccount($colleague, $tenant, BsfStaffRole::Administrator->value, suspended: true);

    actAsFacility($admin, $tenant);

    changeStaffRoleOf($account, 'STAFF')->assertHasNoActionErrors();

    expect($account->fresh()->role)->toBe(BsfStaffRole::Staff->value)
        ->and($account->fresh()->suspended)->toBeTrue()
        ->and(roleChangeAudits())->toBe(1);
});

it('lets an administrator suspend a colleague and records the audit (R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    $colleague = makeStaffUser();
    $account = makeStaffAccount($colleague, $tenant, BsfStaffRole::Staff->value);

    actAsFacility($admin, $tenant);

    Livewire::test(ViewFacilityAccount::class, ['record' => $colleague->profile_id])
        ->callAction(staffAccessAction('suspendStaffAccess'), ['reason' => ''])
        ->assertHasNoActionErrors();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'BSF_STAFF_ACCOUNT_SUSPENDED'))
        ->firstOrFail();

    $notification = Notification::query()->firstOrFail();
    $audience = NotificationAudience::query()->firstOrFail();

    expect($account->fresh()->suspended)->toBeTrue()
        ->and($audit->subject_id)->toBe($colleague->id)
        ->and($audit->details['from'])->toBe('ACTIVE')
        ->and($audit->details['to'])->toBe('SUSPENDED')
        ->and($notification->type()->value('code'))->toBe('BSF_STAFF_ACCOUNT_SUSPENDED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'bsf_staff_account_id' => $account->id,
            'from' => 'ACTIVE',
            'to' => 'SUSPENDED',
        ])
        ->and($audience->user_id)->toBe($colleague->id)
        ->and($audience->role)->toBe(AccountRole::BloodBankStaff);
});

it('lets an administrator reactivate a suspended colleague and records the audit (R3.3)', function (): void {
    $tenant = makeStaffTenant();
    $admin = makeStaffUser();
    makeStaffAccount($admin, $tenant, BsfStaffRole::Administrator->value);
    $colleague = makeStaffUser();
    $account = makeStaffAccount($colleague, $tenant, BsfStaffRole::Staff->value, suspended: true);

    actAsFacility($admin, $tenant);

    Livewire::test(ViewFacilityAccount::class, ['record' => $colleague->profile_id])
        ->callAction(staffAccessAction('reactivateStaffAccess'), ['reason' => ''])
        ->assertHasNoActionErrors();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'BSF_STAFF_ACCOUNT_REACTIVATED'))
        ->firstOrFail();

    $notification = Notification::query()->firstOrFail();
    $audience = NotificationAudience::query()->firstOrFail();

    expect($account->fresh()->suspended)->toBeFalse()
        ->and($audit->subject_id)->toBe($colleague->id)
        ->and($audit->details['from'])->toBe('SUSPENDED')
        ->and($audit->details['to'])->toBe('ACTIVE')
        ->and($notification->type()->value('code'))->toBe('BSF_STAFF_ACCOUNT_REACTIVATED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'bsf_staff_account_id' => $account->id,
            'from' => 'SUSPENDED',
            'to' => 'ACTIVE',
        ])
        ->and($audience->user_id)->toBe($colleague->id)
        ->and($audience->role)->toBe(AccountRole::BloodBankStaff);
});

it('never lets a staff user manage the staff of another facility (R3.3)', function (): void {
    $tenantA = makeStaffTenant('Facility A');
    $tenantB = makeStaffTenant('Facility B');
    $adminA = makeStaffUser();
    $accountA = makeStaffAccount($adminA, $tenantA, BsfStaffRole::Administrator->value);
    $memberB = makeStaffUser();
    $accountB = makeStaffAccount($memberB, $tenantB, BsfStaffRole::Staff->value);

    $policy = new BsfStaffAccountPolicy;

    expect($policy->update($adminA, $accountB))->toBeFalse()
        ->and($policy->suspend($adminA, $accountB))->toBeFalse()
        ->and($policy->changeRole($adminA, $accountB))->toBeFalse()
        ->and($policy->reactivate($adminA, $accountB))->toBeFalse()
        ->and($policy->update($adminA, $accountA))->toBeTrue();
});
