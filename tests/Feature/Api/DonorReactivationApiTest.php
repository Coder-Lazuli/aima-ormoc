<?php

use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

const REACTIVATION_API_DEVICE = '3d9f1c2e-6b7a-4c8d-9e0f-a1b2c3d4e5f6';

beforeEach(function (): void {
    Cache::flush();
    RateLimiter::clear('donor-access-deactivation:*');
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});

/** @return array{0: User, 1: DonorAccount, 2: array<string, string>} */
function reactivationApiDonor(DonorAccountStatus $status = DonorAccountStatus::Active): array
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);
    $account = DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => $status->value]);
    Contact::create([
        'contact' => 'donor@example.test',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    app(DeviceTrustService::class)->trust($user, REACTIVATION_API_DEVICE, 'ANDROID', 'Reactivation test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => REACTIVATION_API_DEVICE])->save();

    return [$user, $account, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => REACTIVATION_API_DEVICE]];
}

function reactivationAuditCount(User $user, string $code): int
{
    return Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', $code))
        ->where('subject_id', $user->id)
        ->where('actor_id', $user->id)
        ->count();
}

it('signs a deactivated donor in and tells the app the account is deactivated (R2.1)', function (): void {
    reactivationApiDonor(DonorAccountStatus::Deactivated);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'donor@example.test',
        'password' => 'password',
        'device_id' => REACTIVATION_API_DEVICE,
    ])
        ->assertOk()
        ->assertJsonPath('user.active_status', 'DEACTIVATED')
        ->assertJsonStructure(['access_token']);
});

it('holds a deactivated donor to reactivating: only the session, sign-out and reactivation answer (R2.1)', function (): void {
    [, , $headers] = reactivationApiDonor(DonorAccountStatus::Deactivated);

    $this->withHeaders($headers)->getJson('/api/v1/donor/history')
        ->assertForbidden()
        ->assertJsonPath('code', 'donor_reactivation_required');
    $this->withHeaders($headers)->getJson('/api/v1/notifications')
        ->assertForbidden()
        ->assertJsonPath('code', 'donor_reactivation_required');

    $this->withHeaders($headers)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.active_status', 'DEACTIVATED');
});

it('reactivates on the donor\'s confirmation, audited as theirs, with no notice (R2.1)', function (): void {
    [$user, $account, $headers] = reactivationApiDonor(DonorAccountStatus::Deactivated);

    $this->withHeaders($headers)->postJson('/api/v1/donor/reactivate')
        ->assertOk()
        ->assertJsonPath('user.active_status', 'ACTIVE');

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and(reactivationAuditCount($user, 'DONOR_ACCOUNT_REACTIVATED'))->toBe(1)
        ->and(Notification::query()->count())->toBe(0);

    $this->withHeaders($headers)->getJson('/api/v1/donor/history')->assertOk();
});

it('answers a second reactivation without recording it again (R2.1)', function (): void {
    [$user, , $headers] = reactivationApiDonor(DonorAccountStatus::Deactivated);

    $this->withHeaders($headers)->postJson('/api/v1/donor/reactivate')->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/reactivate')
        ->assertOk()
        ->assertJsonPath('user.active_status', 'ACTIVE');

    expect(reactivationAuditCount($user, 'DONOR_ACCOUNT_REACTIVATED'))->toBe(1);
});

it('does not let a donor whose profile is blocked reactivate themselves (R2.1, R2.2)', function (): void {
    [$user, $account, $headers] = reactivationApiDonor(DonorAccountStatus::Deactivated);
    $user->profile->update(['block_status' => ProfileBlockStatus::Blocked]);

    $this->withHeaders($headers)->postJson('/api/v1/donor/reactivate')->assertStatus(409);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);
});

it('ends the session of a suspended donor, who can never reactivate themselves (R2.1)', function (): void {
    [$user, , $headers] = reactivationApiDonor(DonorAccountStatus::Suspended);

    $this->withHeaders($headers)->postJson('/api/v1/donor/reactivate')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'donor_account_inactive');

    expect($user->tokens()->count())->toBe(0);
});

it('deactivates on the current password, audited as the donor\'s, and keeps the session to reactivate (R2.1)', function (): void {
    [$user, $account, $headers] = reactivationApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/deactivate', [
        'password' => 'password',
        'version' => $account->fresh()->version,
    ])
        ->assertOk()
        ->assertJsonPath('user.active_status', 'DEACTIVATED');

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated)
        ->and(reactivationAuditCount($user, 'DONOR_ACCOUNT_DEACTIVATED'))->toBe(1)
        ->and(Notification::query()->count())->toBe(0);

    // The app is still signed in: it shows the reactivation confirmation, as the web does.
    $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/reactivate')->assertOk();
});

it('refuses to deactivate on a wrong password and counts the guesses, five a minute (R2.1, web 10.3)', function (): void {
    [, $account, $headers] = reactivationApiDonor();

    foreach (range(1, 5) as $_) {
        $this->withHeaders($headers)->postJson('/api/v1/donor/deactivate', ['password' => 'not-it'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    // Even the right password is refused once the guesses are used up.
    $this->withHeaders($headers)->postJson('/api/v1/donor/deactivate', ['password' => 'password'])
        ->assertStatus(422);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Active);
});

it('refuses to deactivate when the record changed since the app read it, with a conflict (R2.1, OCC)', function (): void {
    [, $account, $headers] = reactivationApiDonor();
    $account->update(['version' => 3]);

    $this->withHeaders($headers)->postJson('/api/v1/donor/deactivate', ['password' => 'password', 'version' => 2])
        ->assertStatus(409);

    expect($account->fresh()->active_status)->toBe(DonorAccountStatus::Active);
});
