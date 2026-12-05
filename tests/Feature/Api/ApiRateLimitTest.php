<?php

use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

const RATE_API_DEVICE = 'f1a2b3c4-5d6e-4f70-8a9b-0c1d2e3f4a5b';

beforeEach(function (): void {
    Cache::flush();
});

/** @return array<string, string> */
function rateApiHeaders(string $email = 'rate@example.test'): array
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'termsconditions_consented' => true,
    ]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    Contact::create([
        'contact' => $email,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);
    app(DeviceTrustService::class)->trust($user, RATE_API_DEVICE, 'ANDROID', 'Rate test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => RATE_API_DEVICE])->save();

    return ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => RATE_API_DEVICE];
}

function rateApiSignIn(string $email): TestResponse
{
    return test()->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => 'wrong',
        'device_id' => RATE_API_DEVICE,
    ]);
}

function rateApiVerify(string $tempToken): TestResponse
{
    return test()->postJson('/api/v1/auth/verify', [
        'temp_token' => $tempToken,
        'code' => '123456',
        'device_id' => RATE_API_DEVICE,
    ]);
}

it('counts wrong sign-ins per email, so one account cannot be hammered but a clinic\'s other donors are not locked out (web 10.3)', function (): void {
    foreach (range(1, 5) as $_) {
        rateApiSignIn('first@example.test')->assertUnauthorized();
    }

    rateApiSignIn('first@example.test')->assertStatus(429);
    // Same address, another account: still allowed.
    rateApiSignIn('second@example.test')->assertUnauthorized();
});

it('counts a code\'s guesses per temporary token (web 10.3)', function (): void {
    foreach (range(1, 5) as $_) {
        rateApiVerify('one-token')->assertStatus(422);
    }

    rateApiVerify('one-token')->assertStatus(429);
    rateApiVerify('another-token')->assertStatus(422);
});

it('holds one address to thirty sign-in calls a minute over login and verify together (web 10.3)', function (): void {
    foreach (range(1, 30) as $n) {
        rateApiVerify("token-{$n}")->assertStatus(422);
    }

    // The thirty-first call, a sign-in this time, is refused: the ceiling is shared.
    rateApiSignIn('anyone@example.test')->assertStatus(429);
});

it('limits the public lookups per address, the blood request reference included (web 10.3)', function (): void {
    foreach (range(1, 60) as $_) {
        $this->getJson('/api/v1/blood-requests/unknown-reference')->assertNotFound();
    }

    $this->getJson('/api/v1/blood-requests/unknown-reference')->assertStatus(429);
    $this->getJson('/api/v1/facilities')->assertStatus(429);
});

it('stops a burst of signed-in calls, twenty in ten seconds, as the web\'s donor panel does (web 10.3)', function (): void {
    $headers = rateApiHeaders();

    foreach (range(1, 20) as $_) {
        $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk();
    }

    $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertStatus(429);
});

it('gives each donor one allowance shared by every signed-in route, so a route with no limit of its own is not a way round it (web 10.3)', function (): void {
    $headers = rateApiHeaders();
    $other = rateApiHeaders('other@example.test');

    foreach (range(1, 20) as $_) {
        $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk();
    }

    // A route that used to have no limit at all shares the donor's allowance...
    $this->withHeaders($headers)->getJson('/api/v1/donor/history')->assertStatus(429);
    $this->withHeaders($headers)->getJson('/api/v1/notifications')->assertStatus(429);
    // ...and another donor's is untouched. (A real request starts with a fresh guard; the test client keeps the last
    // one's user, so it is forgotten here.)
    app('auth')->forgetGuards();
    $this->withHeaders($other)->getJson('/api/v1/auth/me')->assertOk();
});
