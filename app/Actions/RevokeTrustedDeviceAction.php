<?php

namespace App\Actions;

use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\AuditService;
use App\Services\Device\DeviceTrustService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * R1.13 — manual device revocation.
 *
 * A signed-in user drops one of their own trusted devices. One transaction:
 *
 * - the `user_trusted_devices` row for `(user_id, device_id)` is deleted;
 * - every Sanctum personal access token issued to that device is revoked
 *   (App. D.6 adds the `device_id` column, R1.13-e);
 * - the cached trust verdict for the pair is dropped, so the device is treated
 *   as untrusted on its next request and re-challenged per R1.6 (R1.13-c);
 * - `DEVICE_REVOKED` is recorded with the user as actor and the account as
 *   subject (R1.13-f); the device itself is identified in `details`. No notice is sent: the user just did this,
 *   and the page tells them so.
 */
class RevokeTrustedDeviceAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly DeviceTrustService $devices,
    ) {}

    /**
     * @param  string|null  $currentDeviceId  the device the user is acting from, which cannot be revoked here: that
     *                                        would end the session they are using (they sign out instead). Null when
     *                                        the caller does not know it.
     *
     * @throws ValidationException
     */
    public function handle(User $user, UserTrustedDevice $device, ?string $currentDeviceId): void
    {
        DB::transaction(function () use ($user, $device, $currentDeviceId): void {
            $device->refresh();

            if (! $device->exists) {
                throw ValidationException::withMessages([
                    'device' => 'That device is no longer trusted on your account.',
                ]);
            }

            if ($device->user_id !== $user->id) {
                throw ValidationException::withMessages([
                    'device' => 'You can only revoke a device trusted by your own account.',
                ]);
            }

            if ($currentDeviceId !== null && $currentDeviceId !== '' && $device->device_id === $currentDeviceId) {
                throw ValidationException::withMessages([
                    'device' => 'This is the device you are using. Sign out instead.',
                ]);
            }

            $deviceId = $device->device_id;
            $platform = $device->platform;
            $label = $device->label;

            $this->revokeTokens($user, $deviceId);
            app(RegisterPushTokenAction::class)->forget($user, $deviceId);
            app(RegisterWebPushSubscriptionAction::class)->forget($user, $deviceId);

            $device->delete();

            $this->audits->record(
                code: 'DEVICE_REVOKED',
                subjectType: 'users',
                subjectId: $user->id,
                description: $label === null
                    ? 'Revoked a trusted device'
                    : "Revoked trusted device {$label}",
                details: [
                    'device_id' => $deviceId,
                    'platform' => $platform,
                    'label' => $label,
                ],
                actor: $user,
            );

            $this->devices->forget($user, $deviceId);
        });
    }

    /**
     * Revoke the Sanctum tokens issued to this device, leaving every other
     * device's tokens on the account untouched.
     */
    private function revokeTokens(User $user, string $deviceId): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->where('device_id', $deviceId)
            ->delete();
    }
}
