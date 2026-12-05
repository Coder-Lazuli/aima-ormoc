<?php

use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\LoginOtpChallenge;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Device\DeviceTrustService;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

const API_DEVICE_A = '65ca3c96-caf0-4518-a985-78bc405b696a';
const API_DEVICE_B = '0f3b7d2e-91a4-4c5d-8e6f-1a2b3c4d5e6f';

final class ApiAuthRecordingOtpSender implements OtpSender
{
    /** @var list<string> */
    public array $codes = [];

    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        $this->codes[] = $code;
    }
}

beforeEach(function (): void {
    Cache::flush();
    (new AuditActionTypeSeeder)->run();

    $this->sender = new ApiAuthRecordingOtpSender;
    app()->instance(OtpSender::class, $this->sender);
});

/**
 * @param  array<string, mixed>  $userOverrides
 * @return array{0: User, 1: Contact}
 */
function apiAuthDonor(array $userOverrides = [], bool $verifiedContact = true, string $status = 'ACTIVE'): array
{
    $profile = Profile::factory()->create();
    $user = User::factory()->create(array_merge([
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'profile_id' => $profile->id,
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ], $userOverrides));

    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => $status]);

    $contact = Contact::create([
        'contact' => 'donor@example.test',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => $verifiedContact ? now() : null,
    ]);

    return [$user, $contact];
}

/** A trusted device with a token bound to it; returns the request headers to use it. */
function apiAuthSession(User $user, string $deviceId): array
{
    app(DeviceTrustService::class)->trust($user, $deviceId, 'ANDROID', "Phone {$deviceId}");

    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => $deviceId])->save();

    return ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => $deviceId];
}

function apiLogin(string $deviceId = API_DEVICE_A, string $password = 'password', string $email = 'donor@example.test')
{
    return test()->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
        'device_id' => $deviceId,
    ]);
}

it('signs in a trusted device with a verified contact at once, with a token bound to that device (R1.6)', function (): void {
    [$user] = apiAuthDonor();
    app(DeviceTrustService::class)->trust($user, API_DEVICE_A, 'ANDROID', 'Phone');

    $response = apiLogin()->assertOk()->assertJsonPath('token_type', 'Bearer')->assertJsonMissingPath('challenge_required');

    expect($this->sender->codes)->toBe([])
        ->and(PersonalAccessToken::query()->where('device_id', API_DEVICE_A)->count())->toBe(1);

    $this->withHeaders(['Authorization' => 'Bearer '.$response->json('access_token'), 'X-Device-Id' => API_DEVICE_A])
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.id', $user->id);
});

it('issues a challenge and no token when the device is untrusted or the login contact is unverified (R1.6, R1.7)', function (bool $trusted, bool $verified): void {
    [$user] = apiAuthDonor(verifiedContact: $verified);
    if ($trusted) {
        app(DeviceTrustService::class)->trust($user, API_DEVICE_A, 'ANDROID', 'Phone');
    }

    apiLogin()
        ->assertOk()
        ->assertJsonPath('challenge_required', true)
        ->assertJsonMissingPath('access_token');

    expect($this->sender->codes)->toHaveCount(1)
        ->and($user->tokens()->count())->toBe(0);
})->with([
    'untrusted device' => [false, true],
    'unverified contact' => [true, false],
]);

it('trusts the device and issues a device-bound token once the code is verified (R1.6)', function (): void {
    [$user] = apiAuthDonor();

    $tempToken = apiLogin()->json('temp_token');

    $this->postJson('/api/v1/auth/verify', [
        'temp_token' => $tempToken,
        'code' => $this->sender->codes[0],
        'device_id' => API_DEVICE_A,
    ])
        ->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('user.id', $user->id);

    expect(UserTrustedDevice::query()->where('user_id', $user->id)->where('device_id', API_DEVICE_A)->exists())->toBeTrue()
        ->and($user->tokens()->where('device_id', API_DEVICE_A)->count())->toBe(1);
});

it('does not accept the same sign-in code from another device (R1.6)', function (): void {
    apiAuthDonor();

    $tempToken = apiLogin()->json('temp_token');

    $this->postJson('/api/v1/auth/verify', [
        'temp_token' => $tempToken,
        'code' => $this->sender->codes[0],
        'device_id' => API_DEVICE_B,
    ])->assertStatus(422);
});

it('reports a wrong code as a list under the code field and leaves the sign-in open (R1.3)', function (): void {
    apiAuthDonor();

    $tempToken = apiLogin()->json('temp_token');

    $this->postJson('/api/v1/auth/verify', [
        'temp_token' => $tempToken,
        'code' => '000000',
        'device_id' => API_DEVICE_A,
    ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['code' => [0]]]);
});

it('answers an unknown email and a wrong password identically (R1.6)', function (): void {
    apiAuthDonor();

    $wrongPassword = apiLogin(password: 'not-the-password');
    $unknownEmail = apiLogin(email: 'nobody@example.test');

    $wrongPassword->assertUnauthorized();
    $unknownEmail->assertUnauthorized();
    expect($unknownEmail->json())->toBe($wrongPassword->json());
});

it('tells the person a sign-in code could not be sent and leaves none live (R1.3, B72)', function (): void {
    apiAuthDonor();
    app()->instance(OtpSender::class, new class implements OtpSender
    {
        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            throw new RuntimeException('mail server down');
        }
    });

    apiLogin()
        ->assertStatus(422)
        ->assertJsonPath('errors.otp.0', 'We could not send the code. Please try again shortly.');

    expect(LoginOtpChallenge::query()->count())->toBe(0);
});

it('refuses sign-in to a suspended donor account (R2.1)', function (): void {
    apiAuthDonor(status: 'SUSPENDED');

    apiLogin()->assertForbidden();
});

it('ends the session on the next request once the account is no longer active (R1.14)', function (): void {
    [$user] = apiAuthDonor();
    $headers = apiAuthSession($user, API_DEVICE_A);

    $user->donorAccount->update(['active_status' => 'SUSPENDED']);

    $this->withHeaders($headers)->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'donor_account_inactive');

    expect($user->tokens()->count())->toBe(0);
});

it('ends the session on a device that is no longer trusted and sends the app back to sign in (R1.6)', function (): void {
    [$user] = apiAuthDonor();
    $headers = apiAuthSession($user, API_DEVICE_A);

    UserTrustedDevice::query()->where('user_id', $user->id)->delete();
    Cache::flush();

    $this->withHeaders($headers)->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'device_not_trusted');

    expect($user->tokens()->count())->toBe(0);
});

it('rejects a token used from a different device than the one it was issued to (R1.6)', function (): void {
    [$user] = apiAuthDonor();
    $headers = apiAuthSession($user, API_DEVICE_A);
    app(DeviceTrustService::class)->trust($user, API_DEVICE_B, 'ANDROID', 'Other phone');

    $this->withHeaders([...$headers, 'X-Device-Id' => API_DEVICE_B])
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'device_not_trusted');
});

it('revokes another device with its tokens, audits it, and refuses the device in use (R1.13)', function (): void {
    [$user] = apiAuthDonor();
    $headers = apiAuthSession($user, API_DEVICE_A);
    apiAuthSession($user, API_DEVICE_B);

    $this->withHeaders($headers)->deleteJson('/api/v1/donor/devices/'.API_DEVICE_B)->assertOk();

    expect(UserTrustedDevice::query()->where('user_id', $user->id)->pluck('device_id')->all())->toBe([API_DEVICE_A])
        ->and($user->tokens()->pluck('device_id')->all())->toBe([API_DEVICE_A])
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'DEVICE_REVOKED'))->where('subject_id', $user->id)->count())->toBe(1);

    $this->withHeaders($headers)->deleteJson('/api/v1/donor/devices/'.API_DEVICE_A)->assertStatus(422);

    expect(UserTrustedDevice::query()->where('device_id', API_DEVICE_A)->exists())->toBeTrue();
});

it('cannot revoke a device trusted by another donor (R1.13)', function (): void {
    [$user] = apiAuthDonor();
    $headers = apiAuthSession($user, API_DEVICE_A);
    $other = User::factory()->create(['status' => 'VERIFIED']);
    app(DeviceTrustService::class)->trust($other, API_DEVICE_B, 'ANDROID', 'Not yours');

    $this->withHeaders($headers)->deleteJson('/api/v1/donor/devices/'.API_DEVICE_B)->assertNotFound();

    expect(UserTrustedDevice::query()->where('user_id', $other->id)->exists())->toBeTrue();
});

it('holds every route but the session and the Terms until the Terms are accepted, and records the acceptance once (R1.15)', function (): void {
    [$user] = apiAuthDonor(['termsconditions_consented' => false]);
    $headers = apiAuthSession($user, API_DEVICE_A);

    $this->withHeaders($headers)->getJson('/api/v1/donor/devices')
        ->assertForbidden()
        ->assertJsonPath('code', 'terms_not_accepted');
    $this->withHeaders($headers)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.termsconditions_consented', false);

    $this->withHeaders($headers)->postJson('/api/v1/donor/terms/accept')->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/terms/accept')->assertOk();

    $this->withHeaders($headers)->getJson('/api/v1/donor/devices')->assertOk();
    expect(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'TERMS_ACCEPTED'))->where('subject_id', $user->id)->count())->toBe(1);
});

it('reports the date the donor may give again from their standing, not a second formula (R6.3)', function (): void {
    [$user] = apiAuthDonor();
    $headers = apiAuthSession($user, API_DEVICE_A);
    $donor = Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => DeferralSeverity::Temporary,
        'deferred_until' => now()->addDays(5),
    ]);
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => now()->subDays(10),
        'ended_at' => now()->subDays(10),
    ]);

    // A deferral that ends sooner than the interval does not shorten the wait.
    $this->withHeaders($headers)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.eligible_date', now()->subDays(10)->startOfDay()->addDays(Donor::DONATION_INTERVAL_DAYS)->toDateString());
});

it('limits sign-in attempts (web 10.3)', function (): void {
    apiAuthDonor();

    foreach (range(1, 5) as $_) {
        apiLogin(password: 'wrong')->assertUnauthorized();
    }

    apiLogin(password: 'wrong')->assertStatus(429);
});
