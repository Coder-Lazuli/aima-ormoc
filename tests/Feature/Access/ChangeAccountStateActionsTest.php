<?php

use App\Actions\ChangeAppAdminAccountStateAction;
use App\Actions\ChangeBsfStaffAccountStateAction;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonorAccount;
use App\Models\User;
use App\Policies\BsfStaffAccountPolicy;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R1.18, R3.3, R3.5: one access at a time, never cascading, with the guards on
 * self-suspension.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->facility = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->appAdmin = User::factory()->withAppAdmin()->create();
});

function casStaffAccount(BsfVerified $facility, BsfStaffRole $role, ?User $user = null): BsfStaffAccount
{
    $user ??= User::factory()->create();

    return BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role->value,
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function casAudit(string $code): ?Audit
{
    return Audit::query()->whereHas('action', fn ($q) => $q->where('code', $code))->latest('id')->first();
}

it('lets an app admin suspend and reactivate staff of any facility, touching only that access (R1.18, R3.3)', function (): void {
    $account = casStaffAccount($this->facility, BsfStaffRole::Staff);
    DonorAccount::factory()->create(['user_id' => $account->user_id]);

    app(ChangeBsfStaffAccountStateAction::class)->suspend($account, $this->appAdmin, 'Left the facility');

    expect($account->fresh()->suspended)->toBeTrue()
        ->and($account->user->donorAccount->fresh()->active_status->value)->toBe('ACTIVE')
        ->and(casAudit('BSF_STAFF_ACCOUNT_SUSPENDED')->details['reason'] ?? null)->toBe('Left the facility');

    app(ChangeBsfStaffAccountStateAction::class)->reactivate($account->fresh(), $this->appAdmin);

    expect($account->fresh()->suspended)->toBeFalse()
        ->and(casAudit('BSF_STAFF_ACCOUNT_REACTIVATED'))->not->toBeNull();
});

it('refuses a BSF administrator acting on another facility, and plain staff acting at all (R1.18)', function (): void {
    $other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $target = casStaffAccount($other, BsfStaffRole::Staff);

    $foreignAdmin = casStaffAccount($this->facility, BsfStaffRole::Administrator)->user->fresh();
    $plain = casStaffAccount($this->facility, BsfStaffRole::Staff)->user->fresh();

    expect(fn () => app(ChangeBsfStaffAccountStateAction::class)->suspend($target, $foreignAdmin))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ChangeBsfStaffAccountStateAction::class)->suspend($target, $plain))->toThrow(AuthorizationException::class)
        ->and($target->fresh()->suspended)->toBeFalse();
});

it('lets an app admin suspend or demote a facility\'s only administrator, so a mistake can be corrected (R1.18, R3.3)', function (): void {
    $only = casStaffAccount($this->facility, BsfStaffRole::Administrator);
    $mistake = casStaffAccount($this->facility, BsfStaffRole::Administrator);

    app(ChangeBsfStaffAccountStateAction::class)->suspend($mistake, $this->appAdmin);
    app(ChangeBsfStaffAccountStateAction::class)->suspend($only, $this->appAdmin);
    app(ChangeBsfStaffAccountStateAction::class)->reactivate($only, $this->appAdmin);
    app(ChangeBsfStaffAccountStateAction::class)->changeRole($only, BsfStaffRole::Staff->value, $this->appAdmin);

    expect($mistake->fresh()->suspended)->toBeTrue()
        ->and($only->fresh()->suspended)->toBeFalse()
        ->and($only->fresh()->role)->toBe(BsfStaffRole::Staff->value);
});

it('refuses a request from an administrator who was suspended meanwhile, so two cannot suspend each other (R3.3)', function (): void {
    $a = casStaffAccount($this->facility, BsfStaffRole::Administrator);
    $b = casStaffAccount($this->facility, BsfStaffRole::Administrator);
    $actorB = $b->user;

    app(ChangeBsfStaffAccountStateAction::class)->suspend($b, $a->user);

    // B's request arrives after B was suspended: B is no longer an administrator who can act.
    expect(fn () => app(ChangeBsfStaffAccountStateAction::class)->suspend($a, $actorB))->toThrow(AuthorizationException::class);

    expect($a->fresh()->suspended)->toBeFalse();
});
it('changes a staff role and records it (R3.3)', function (): void {
    $account = casStaffAccount($this->facility, BsfStaffRole::Staff);

    app(ChangeBsfStaffAccountStateAction::class)->changeRole($account, BsfStaffRole::Administrator->value, $this->appAdmin);

    expect($account->fresh()->role)->toBe(BsfStaffRole::Administrator->value)
        ->and(casAudit('BSF_STAFF_ROLE_CHANGED')->details['to'] ?? null)->toBe(BsfStaffRole::Administrator->value);
});

it('lets an app admin suspend another app admin but never themselves or the last active one (R3.5)', function (): void {
    $second = User::factory()->withAppAdmin()->create();

    app(ChangeAppAdminAccountStateAction::class)->suspend($second->appAdminAccount, $this->appAdmin, 'Left the team');
    expect($second->appAdminAccount->fresh()->suspended)->toBeTrue()
        ->and(casAudit('APP_ADMIN_ACCOUNT_SUSPENDED')->details['reason'] ?? null)->toBe('Left the team');

    // The first admin is now the only active one, and cannot suspend themselves anyway.
    expect(fn () => app(ChangeAppAdminAccountStateAction::class)->suspend($this->appAdmin->appAdminAccount, $this->appAdmin))->toThrow(AuthorizationException::class);

    app(ChangeAppAdminAccountStateAction::class)->reactivate($second->appAdminAccount->fresh(), $this->appAdmin);
    expect($second->appAdminAccount->fresh()->suspended)->toBeFalse();
});

it('does not let the last active app admin be suspended by a concurrently suspended admin (R3.5)', function (): void {
    $second = User::factory()->withAppAdmin()->create();
    AppAdminAccount::query()->whereKey($second->appAdminAccount->id)->update(['suspended' => true]);

    // The only active admin is $this->appAdmin; a suspended admin cannot act, and nobody else can.
    $actor = $second->fresh();

    expect(fn () => app(ChangeAppAdminAccountStateAction::class)->suspend($this->appAdmin->appAdminAccount, $actor))->toThrow(AuthorizationException::class)
        ->and($this->appAdmin->appAdminAccount->fresh()->suspended)->toBeFalse();
});

it('lets an app admin move staff to another active facility, keeping the role, audited (R1.18)', function (): void {
    $other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    casStaffAccount($this->facility, BsfStaffRole::Administrator);
    $account = casStaffAccount($this->facility, BsfStaffRole::Staff);

    app(ChangeBsfStaffAccountStateAction::class)->changeFacility($account, $other->id, $this->appAdmin);

    expect($account->fresh()->bsf_verified_id)->toBe($other->id)
        ->and($account->fresh()->role)->toBe(BsfStaffRole::Staff->value)
        ->and(casAudit('BSF_STAFF_FACILITY_CHANGED')->details['to_facility_id'] ?? null)->toBe($other->id);
});

it('leaves moving staff to an app admin: a BSF administrator and a person on their own account are refused (R1.18)', function (): void {
    $other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $admin = casStaffAccount($this->facility, BsfStaffRole::Administrator);
    $account = casStaffAccount($this->facility, BsfStaffRole::Staff);

    expect(fn () => app(ChangeBsfStaffAccountStateAction::class)->changeFacility($account, $other->id, $admin->user))->toThrow(AuthorizationException::class)
        ->and($account->fresh()->bsf_verified_id)->toBe($this->facility->id);

    // The app admin's own staff access is not theirs to move.
    $own = casStaffAccount($this->facility, BsfStaffRole::Staff, $this->appAdmin);

    expect(fn () => app(ChangeBsfStaffAccountStateAction::class)->changeFacility($own, $other->id, $this->appAdmin))->toThrow(AuthorizationException::class);
});

it('refuses a facility that is not active, but moves a facility\'s only administrator away if an app admin says so (R1.18, R3.3)', function (): void {
    $suspended = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Suspended->value])->fresh();
    $active = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $only = casStaffAccount($this->facility, BsfStaffRole::Administrator);
    $staff = casStaffAccount($this->facility, BsfStaffRole::Staff);

    expect(fn () => app(ChangeBsfStaffAccountStateAction::class)->changeFacility($staff, $suspended->id, $this->appAdmin))->toThrow(ValidationException::class, 'active verified facility');

    expect($staff->fresh()->bsf_verified_id)->toBe($this->facility->id);

    app(ChangeBsfStaffAccountStateAction::class)->changeFacility($only, $active->id, $this->appAdmin);

    expect($only->fresh()->bsf_verified_id)->toBe($active->id);
});

it('treats an app admin as a facility administrator inside the facility panel, so they cannot move staff there (R1.18)', function (): void {
    $other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $account = casStaffAccount($this->facility, BsfStaffRole::Staff);
    $policy = app(BsfStaffAccountPolicy::class);

    expect($policy->changeFacility($this->appAdmin, $account))->toBeTrue();

    Filament::setCurrentPanel(Filament::getPanel('facility'));

    expect($policy->changeFacility($this->appAdmin, $account))->toBeFalse();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});
