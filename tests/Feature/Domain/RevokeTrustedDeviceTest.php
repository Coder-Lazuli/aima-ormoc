<?php

use App\Actions\RevokeTrustedDeviceAction;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Auth\LoginChallengeService;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function revokeMakeUser(): User
{
    return User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);
}

function revokeMakeVerifiedContact(User $user, string $value = 'owner@example.com'): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);
}

function revokeMakeDevice(User $user, string $deviceId, string $label = 'Chrome on Windows'): UserTrustedDevice
{
    return UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'label' => $label,
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);
}

it('deletes the trust row, audits DEVICE_REVOKED as the user and sends no notice (R1.13)', function (): void {
    $user = revokeMakeUser();
    $deviceId = (string) Str::uuid();
    $device = revokeMakeDevice($user, $deviceId);

    $otherDeviceId = (string) Str::uuid();
    revokeMakeDevice($user, $otherDeviceId, 'Safari on macOS');

    app(RevokeTrustedDeviceAction::class)->handle($user, $device, null);

    expect(UserTrustedDevice::query()->where('user_id', $user->id)->where('device_id', $deviceId)->exists())->toBeFalse()
        ->and(UserTrustedDevice::query()->where('user_id', $user->id)->where('device_id', $otherDeviceId)->exists())->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'DEVICE_REVOKED'))
        ->firstOrFail();

    expect($audit->actor_id)->toBe($user->id)
        ->and($audit->is_system)->toBeFalse()
        ->and($audit->subject_type)->toBe('users')
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->details['device_id'])->toBe($deviceId)
        ->and($audit->details['label'])->toBe('Chrome on Windows');

    Queue::assertNothingPushed();
});

it('treats a revoked device as untrusted and re-challenges it', function (): void {
    $user = revokeMakeUser();
    $contact = revokeMakeVerifiedContact($user);
    $deviceId = (string) Str::uuid();
    $device = revokeMakeDevice($user, $deviceId);

    $trust = app(DeviceTrustService::class);

    // Warm the per-pair trust cache the way an authenticated request would.
    expect($trust->isTrusted($user, $deviceId))->toBeTrue();

    app(RevokeTrustedDeviceAction::class)->handle($user, $device, null);

    expect($trust->isTrusted($user, $deviceId))->toBeFalse()
        ->and(app(LoginChallengeService::class)->challengeRequired($user, $deviceId, $contact))->toBeTrue();
});

it('keeps the trust cache valid when the revocation transaction rolls back', function (): void {
    $user = revokeMakeUser();
    $deviceId = (string) Str::uuid();
    $device = revokeMakeDevice($user, $deviceId);
    $trust = app(DeviceTrustService::class);

    expect($trust->isTrusted($user, $deviceId))->toBeTrue();
    AuditActionType::where('code', 'DEVICE_REVOKED')->delete();

    expect(fn () => app(RevokeTrustedDeviceAction::class)->handle($user, $device, null))
        ->toThrow(RuntimeException::class)
        ->and(UserTrustedDevice::query()->whereKey($device->getKey())->exists())->toBeTrue()
        ->and(Cache::has('device-trust:'.$user->id.':'.$deviceId))->toBeTrue();
});

it('refuses to revoke a device trusted by another account', function (): void {
    $owner = revokeMakeUser();
    $other = revokeMakeUser();
    $device = revokeMakeDevice($owner, (string) Str::uuid());

    expect(fn () => app(RevokeTrustedDeviceAction::class)->handle($other, $device, null))
        ->toThrow(ValidationException::class, 'You can only revoke a device trusted by your own account.');

    expect(UserTrustedDevice::query()->whereKey($device->getKey())->exists())->toBeTrue()
        ->and(Audit::query()->count())->toBe(0);
});

it('refuses to revoke a device whose trust row is already gone', function (): void {
    $user = revokeMakeUser();
    $device = revokeMakeDevice($user, (string) Str::uuid());

    app(RevokeTrustedDeviceAction::class)->handle($user, $device, null);

    expect(fn () => app(RevokeTrustedDeviceAction::class)->handle($user, $device, null))
        ->toThrow(ValidationException::class, 'That device is no longer trusted on your account.');

    expect(Audit::query()->count())->toBe(1);
});

it('refuses to revoke the device the user is acting from, and revokes any other (R1.13)', function (): void {
    $user = revokeMakeUser();
    $current = revokeMakeDevice($user, 'device-in-use');
    $other = revokeMakeDevice($user, (string) Str::uuid(), 'Safari on macOS');

    expect(fn () => app(RevokeTrustedDeviceAction::class)->handle($user, $current, 'device-in-use'))
        ->toThrow(ValidationException::class, 'Sign out instead');

    expect(UserTrustedDevice::query()->whereKey($current->getKey())->exists())->toBeTrue()
        ->and(Audit::query()->count())->toBe(0);

    app(RevokeTrustedDeviceAction::class)->handle($user, $other, 'device-in-use');

    expect(UserTrustedDevice::query()->whereKey($other->getKey())->exists())->toBeFalse();
});
