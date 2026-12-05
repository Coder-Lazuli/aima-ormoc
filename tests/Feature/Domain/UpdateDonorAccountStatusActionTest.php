<?php

use App\Actions\UpdateDonorAccountStatusAction;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\Audit;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function makeStatusAccount(): DonorAccount
{
    $profile = Profile::factory()->create(['first_name' => 'Donor', 'last_name' => 'User']);
    $user = User::factory()->create(['profile_id' => $profile->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);

    return DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => DonorAccountStatus::Active->value,
        'created_at' => now(),
    ])->refresh();
}

it('increments the version counter on a successful status change', function (): void {
    $account = makeStatusAccount();

    expect($account->version)->toBe(1);

    app(UpdateDonorAccountStatusAction::class)->handle($account, DonorAccountStatus::Suspended);

    expect($account->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and($account->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and($account->fresh()->version)->toBe(2)
        ->and(Notification::query()->count())->toBe(0);
});

it('accepts a matching base version and still increments', function (): void {
    $account = makeStatusAccount();

    app(UpdateDonorAccountStatusAction::class)->handle(
        $account,
        DonorAccountStatus::Suspended,
        baseVersion: 1,
    );

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and($account->fresh()->version)->toBe(2);
});

it('rejects a stale base version without changing status or auditing', function (): void {
    $account = makeStatusAccount();
    $account->forceFill(['version' => 2])->save();

    expect(fn () => app(UpdateDonorAccountStatusAction::class)->handle(
        $account,
        DonorAccountStatus::Suspended,
        baseVersion: 1,
    ))->toThrow(ValidationException::class, 'This record was modified by another user. Please refresh and try again.');

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and($account->fresh()->version)->toBe(2)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('returns the account unchanged when the status is not different', function (): void {
    $account = makeStatusAccount();

    $result = app(UpdateDonorAccountStatusAction::class)->handle($account, DonorAccountStatus::Active);

    expect($result->version)->toBe(1)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('does not notify for self-deactivation', function (): void {
    $account = makeStatusAccount();
    $this->actingAs($account->user);

    app(UpdateDonorAccountStatusAction::class)->handle($account, DonorAccountStatus::Deactivated);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'DONOR_ACCOUNT_DEACTIVATED'))->exists())->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);
});

it('does not notify for an authenticated non-admin status change', function (): void {
    $account = makeStatusAccount();
    $this->actingAs($account->user);

    app(UpdateDonorAccountStatusAction::class)->handle($account, DonorAccountStatus::Suspended);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and(Notification::query()->count())->toBe(0);
});

it('preserves a suspension saved before a stale self-reactivation reaches the write boundary', function (): void {
    $account = makeStatusAccount();
    $account->update(['active_status' => DonorAccountStatus::Deactivated]);
    $actor = $account->user;
    DonorAccount::query()->whereKey($account->id)->update(['active_status' => DonorAccountStatus::Suspended]);

    expect(fn () => app(UpdateDonorAccountStatusAction::class)->handle(
        $account,
        DonorAccountStatus::Active,
        actor: $actor,
    ))->toThrow(ValidationException::class, 'Your donor access changed. Refresh the page and try again.');

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('rejects self-service changes for a blocked profile', function (): void {
    $account = makeStatusAccount();
    $account->update(['active_status' => DonorAccountStatus::Deactivated]);
    $account->user->profile->update(['block_status' => ProfileBlockStatus::Blocked]);

    expect(fn () => app(UpdateDonorAccountStatusAction::class)->handle(
        $account,
        DonorAccountStatus::Active,
        actor: $account->user,
    ))->toThrow(ValidationException::class);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('records one self-service transition when a donor repeats reactivation', function (): void {
    $account = makeStatusAccount();
    $account->update(['active_status' => DonorAccountStatus::Deactivated]);
    $action = app(UpdateDonorAccountStatusAction::class);

    $action->handle($account, DonorAccountStatus::Active, actor: $account->user);
    $action->handle($account, DonorAccountStatus::Active, actor: $account->user);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and($account->fresh()->version)->toBe(2)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'DONOR_ACCOUNT_REACTIVATED'))->count())->toBe(1)
        ->and(Notification::query()->count())->toBe(0);
});
