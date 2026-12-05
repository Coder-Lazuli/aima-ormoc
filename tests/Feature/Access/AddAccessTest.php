<?php

use App\Actions\RegisterAccountAction;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R1.18: adding access to a person who already has an account.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->facility = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->appAdmin = User::factory()->withAppAdmin()->create();
});

function addStaffActor(BsfVerified $facility, BsfStaffRole $role): User
{
    $user = User::factory()->create();

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role->value,
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

it('lets an app admin add BSF staff access at any facility to an existing user (R1.18)', function (): void {
    $user = User::factory()->create();

    app(RegisterAccountAction::class)->addAccess($user, ['bsf_staff' => ['bsf_verified_id' => $this->other->id, 'role' => 'STAFF']], $this->appAdmin);

    expect($user->bsfStaffAccount()->first()->bsf_verified_id)->toBe($this->other->id);
});

it('lets a BSF administrator add staff access, as Administrator too, for their own facility only (R1.18, R3.3)', function (): void {
    $admin = addStaffActor($this->facility, BsfStaffRole::Administrator);
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);

    expect(fn () => app(RegisterAccountAction::class)->addAccess($user, ['bsf_staff' => ['bsf_verified_id' => $this->other->id, 'role' => 'STAFF']], $admin))
        ->toThrow(AuthorizationException::class);

    app(RegisterAccountAction::class)->addAccess($user, ['bsf_staff' => ['bsf_verified_id' => $this->facility->id, 'role' => 'ADMINISTRATOR']], $admin);

    expect($user->bsfStaffAccount()->first()->role)->toBe('ADMINISTRATOR');
});

it('does not let plain staff add anything but Donor, and only with a donor record (R1.18)', function (): void {
    $staff = addStaffActor($this->facility, BsfStaffRole::Staff);
    $user = User::factory()->create();

    // Without a donor record a blood bank does not even reach the person; an app admin sees the refusal.
    expect(fn () => app(RegisterAccountAction::class)->addAccess($user, ['donor' => true], $this->appAdmin))->toThrow(ValidationException::class)
        ->and(fn () => app(RegisterAccountAction::class)->addAccess($user, ['donor' => true], $staff))->toThrow(AuthorizationException::class);

    Donor::factory()->create(['profile_id' => $user->profile_id]);

    expect(fn () => app(RegisterAccountAction::class)->addAccess($user, ['app_admin' => true], $staff))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RegisterAccountAction::class)->addAccess($user, ['bsf_staff' => ['bsf_verified_id' => $this->facility->id, 'role' => 'STAFF']], $staff))->toThrow(AuthorizationException::class);

    app(RegisterAccountAction::class)->addAccess($user, ['donor' => true], $staff);

    expect(DonorAccount::query()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('refuses an access the person already holds and a person outside the actor reach (R1.18)', function (): void {
    $user = User::factory()->create();
    app(RegisterAccountAction::class)->addAccess($user, ['bsf_staff' => ['bsf_verified_id' => $this->facility->id, 'role' => 'STAFF']], $this->appAdmin);

    expect(fn () => app(RegisterAccountAction::class)->addAccess($user->fresh(), ['bsf_staff' => ['bsf_verified_id' => $this->other->id, 'role' => 'STAFF']], $this->appAdmin))
        ->toThrow(ValidationException::class, 'already holds');

    $foreignAdmin = addStaffActor($this->other, BsfStaffRole::Administrator);

    expect(fn () => app(RegisterAccountAction::class)->addAccess($user->fresh(), ['donor' => true], $foreignAdmin))
        ->toThrow(AuthorizationException::class);
});

it('can add App Administrator access only as an app admin (R1.18, R3.5)', function (): void {
    $user = User::factory()->create();
    $admin = addStaffActor($this->facility, BsfStaffRole::Administrator);

    expect(fn () => app(RegisterAccountAction::class)->addAccess($user, ['app_admin' => true], $admin))->toThrow(AuthorizationException::class);

    app(RegisterAccountAction::class)->addAccess($user, ['app_admin' => true], $this->appAdmin);

    expect($user->appAdminAccount()->exists())->toBeTrue();
});
