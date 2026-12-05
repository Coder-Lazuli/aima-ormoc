<?php

use App\Models\DonorAccount;
use App\Models\User;
use App\Models\UserPushToken;
use App\Services\Device\DeviceTrustService;

/*
| R6.1: the app tells the server where to push for the phone it is on. One token per donor device; a token follows
| the phone, so a donor who signs in on a phone another donor used is the only one it reaches; and a phone that
| signs out, or that the donor revokes, is not pushed to again.
*/

const PUSH_API_DEVICE = '7d1b2c3a-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

/** @return array{0: User, 1: array<string, string>} */
function pushApiDonor(string $deviceId = PUSH_API_DEVICE): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);

    return [$user, pushApiSession($user, $deviceId)];
}

/** @return array<string, string> */
function pushApiSession(User $user, string $deviceId): array
{
    app(DeviceTrustService::class)->trust($user, $deviceId, 'ANDROID', 'Push test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => $deviceId])->save();

    return ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => $deviceId];
}

it('keeps one push token for the phone, replacing it when the phone sends a new one (R6.1)', function (): void {
    [$user, $headers] = pushApiDonor();

    $this->withHeaders($headers)->putJson('/api/v1/donor/push-token', ['token' => 'first-token'])->assertOk();
    $this->withHeaders($headers)->putJson('/api/v1/donor/push-token', ['token' => 'second-token'])->assertOk();

    expect(UserPushToken::query()->where('user_id', $user->id)->get()->map->only(['device_id', 'token'])->all())
        ->toBe([['device_id' => PUSH_API_DEVICE, 'token' => 'second-token']]);
});

it('moves a token to the donor now signed in on that phone, so the earlier donor is no longer pushed to (R6.1)', function (): void {
    [$earlier, $earlierHeaders] = pushApiDonor('earlier-donor-device');
    [$later, $laterHeaders] = pushApiDonor('later-donor-device');
    $this->withHeaders($earlierHeaders)->putJson('/api/v1/donor/push-token', ['token' => 'shared-phone'])->assertOk();
    app('auth')->forgetGuards(); // two requests in one test would otherwise both be the first donor

    $this->withHeaders($laterHeaders)->putJson('/api/v1/donor/push-token', ['token' => 'shared-phone'])->assertOk();

    expect(UserPushToken::query()->where('token', 'shared-phone')->pluck('user_id')->all())->toBe([$later->id])
        ->and(UserPushToken::query()->where('user_id', $earlier->id)->exists())->toBeFalse();
});

it('refuses an empty or oversized token (R6.1)', function (mixed $token): void {
    [, $headers] = pushApiDonor();

    $this->withHeaders($headers)->putJson('/api/v1/donor/push-token', ['token' => $token])->assertUnprocessable();
})->with([[null], [''], [str_repeat('x', 513)]]);

it('does not take a token from an untrusted device or without signing in (R6.1)', function (): void {
    [$user, $headers] = pushApiDonor();

    $this->putJson('/api/v1/donor/push-token', ['token' => 'a-token'])->assertUnauthorized();
    $this->withHeaders([...$headers, 'X-Device-Id' => 'a-device-never-trusted'])
        ->putJson('/api/v1/donor/push-token', ['token' => 'a-token'])->assertUnauthorized();

    expect(UserPushToken::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('removes this phone\'s token on request and leaves the donor\'s other phones (R6.1)', function (): void {
    [$user, $headers] = pushApiDonor();
    UserPushToken::create(['user_id' => $user->id, 'device_id' => PUSH_API_DEVICE, 'token' => 'this-phone']);
    UserPushToken::create(['user_id' => $user->id, 'device_id' => 'the-other-phone', 'token' => 'other-phone']);

    $this->withHeaders($headers)->deleteJson('/api/v1/donor/push-token')->assertOk();

    expect(UserPushToken::query()->where('user_id', $user->id)->pluck('token')->all())->toBe(['other-phone']);
});

it('stops pushing to a phone that signs out, without the app having to ask (R6.1)', function (): void {
    [$user, $headers] = pushApiDonor();
    UserPushToken::create(['user_id' => $user->id, 'device_id' => PUSH_API_DEVICE, 'token' => 'this-phone']);
    UserPushToken::create(['user_id' => $user->id, 'device_id' => 'the-other-phone', 'token' => 'other-phone']);

    $this->withHeaders($headers)->postJson('/api/v1/auth/logout')->assertOk();

    expect(UserPushToken::query()->where('user_id', $user->id)->pluck('token')->all())->toBe(['other-phone']);
});

it('stops pushing to a device the donor revokes (R6.1, R1.13)', function (): void {
    [$user, $headers] = pushApiDonor();
    pushApiSession($user, 'the-lost-phone');
    UserPushToken::create(['user_id' => $user->id, 'device_id' => 'the-lost-phone', 'token' => 'lost-phone']);
    UserPushToken::create(['user_id' => $user->id, 'device_id' => PUSH_API_DEVICE, 'token' => 'this-phone']);

    $this->withHeaders($headers)->deleteJson('/api/v1/donor/devices/the-lost-phone')->assertOk();

    expect(UserPushToken::query()->where('user_id', $user->id)->pluck('token')->all())->toBe(['this-phone']);
});

it('stops pushing to the phones a password change signs out, not the one that made the change (R1.8, R6.1)', function (): void {
    [$user, $headers] = pushApiDonor();
    pushApiSession($user, 'the-other-phone');
    UserPushToken::create(['user_id' => $user->id, 'device_id' => PUSH_API_DEVICE, 'token' => 'this-phone']);
    UserPushToken::create(['user_id' => $user->id, 'device_id' => 'the-other-phone', 'token' => 'other-phone']);

    $user->endAppSessions($user->tokens()->where('device_id', PUSH_API_DEVICE)->value('id'));

    expect(UserPushToken::query()->where('user_id', $user->id)->pluck('token')->all())->toBe(['this-phone']);
});
