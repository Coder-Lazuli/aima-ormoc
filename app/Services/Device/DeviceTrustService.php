<?php

namespace App\Services\Device;

use App\Enums\AccountRole;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * R1.6 — device trust lookup and first-trust recording.
 *
 * isTrusted() consults user_trusted_devices on (user_id, device_id) and caches
 * the verdict per (user_id, device_id) for a short window, satisfying the
 * spec's continuous-verification requirement without a database hit on every
 * authenticated request. trust() inserts the device on first trust and records
 * DEVICE_TRUSTED; repeat logins on an already-trusted device only refresh
 * last_logged_in_at and never re-audit.
 */
class DeviceTrustService
{
    public const TRUST_CACHE_TTL_SECONDS = 300;

    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    public function isTrusted(User $user, ?string $deviceId): bool
    {
        if ($deviceId === null || $deviceId === '') {
            return false;
        }

        $cacheKey = $this->cacheKey($user->id, $deviceId);

        if (Cache::has($cacheKey)) {
            return (bool) Cache::get($cacheKey);
        }

        $trusted = UserTrustedDevice::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->exists();

        Cache::put($cacheKey, $trusted, self::TRUST_CACHE_TTL_SECONDS);

        return $trusted;
    }

    /**
     * Record a device as trusted after it passes a successful challenge.
     *
     * When platform/label are omitted they are derived from the request
     * User-Agent. Only the first trust of a device emits DEVICE_TRUSTED, and its notice only goes out when the
     * person already had another trusted device.
     */
    public function trust(User $user, string $deviceId, ?string $platform = null, ?string $label = null): void
    {
        $platform ??= $this->detectPlatform();
        $label ??= $this->detectLabel();

        $cacheKey = $this->cacheKey($user->id, $deviceId);

        $existing = UserTrustedDevice::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->first();

        if ($existing !== null) {
            $existing->forceFill(['last_logged_in_at' => now()])->save();

            DB::afterCommit(fn () => Cache::put($cacheKey, true, self::TRUST_CACHE_TTL_SECONDS));

            return;
        }

        // A person's first device is the one they are signing in on, so there is nothing to warn them about.
        $hasOtherDevice = UserTrustedDevice::query()->where('user_id', $user->id)->exists();

        UserTrustedDevice::create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'platform' => $platform,
            'label' => $label,
            'trusted_at' => now(),
            'last_logged_in_at' => now(),
        ]);

        $this->audits->record(
            code: 'DEVICE_TRUSTED',
            subjectType: 'users',
            subjectId: $user->id,
            description: 'Device trusted after passing the login challenge',
            details: [
                'device_id' => $deviceId,
                'platform' => $platform,
                'label' => $label,
            ],
            actor: $user,
        );

        if ($hasOtherDevice) {
            $this->notifications->create(
                code: 'DEVICE_TRUSTED',
                payload: [
                    'device_id' => $deviceId,
                    'platform' => $platform,
                    'label' => $label,
                ],
                recipients: [new NotificationRecipient($user, AccountRole::All)],
            );
        }

        DB::afterCommit(fn () => Cache::put($cacheKey, true, self::TRUST_CACHE_TTL_SECONDS));
    }

    /**
     * Drop the cached verdict for one device.
     *
     * R1.13 revocation calls this so a revoked device is challenged on its very
     * next request instead of at the end of the TTL window (R1.6's window is an
     * upper bound, not a requirement to stay trusted that long).
     */
    public function forget(User $user, string $deviceId): void
    {
        $cacheKey = $this->cacheKey($user->id, $deviceId);

        DB::afterCommit(fn () => Cache::forget($cacheKey));
    }

    private function cacheKey(int $userId, string $deviceId): string
    {
        return "device-trust:{$userId}:{$deviceId}";
    }

    private function detectPlatform(): string
    {
        $userAgent = mb_strtolower((string) request()->userAgent());

        if (str_contains($userAgent, 'iphone') || str_contains($userAgent, 'ipad') || str_contains($userAgent, 'ipod')) {
            return 'IOS';
        }

        if (str_contains($userAgent, 'android')) {
            return 'ANDROID';
        }

        return 'WEB';
    }

    private function detectLabel(): ?string
    {
        $parts = array_filter([$this->detectBrowser(), $this->detectOs()]);

        return $parts === [] ? null : implode(' on ', $parts);
    }

    private function detectBrowser(): ?string
    {
        $userAgent = mb_strtolower((string) request()->userAgent());

        return match (true) {
            str_contains($userAgent, 'edg/') => 'Edge',
            str_contains($userAgent, 'opr/') => 'Opera',
            str_contains($userAgent, 'firefox/'), str_contains($userAgent, 'fxios/') => 'Firefox',
            str_contains($userAgent, 'chrome/'), str_contains($userAgent, 'crios/') => 'Chrome',
            str_contains($userAgent, 'safari/') => 'Safari',
            default => null,
        };
    }

    private function detectOs(): ?string
    {
        $userAgent = mb_strtolower((string) request()->userAgent());

        return match (true) {
            str_contains($userAgent, 'windows') => 'Windows',
            str_contains($userAgent, 'android') => 'Android',
            str_contains($userAgent, 'iphone'), str_contains($userAgent, 'ipad'), str_contains($userAgent, 'ipod') => 'iOS',
            str_contains($userAgent, 'mac os x'), str_contains($userAgent, 'macintosh') => 'macOS',
            str_contains($userAgent, 'linux') => 'Linux',
            default => null,
        };
    }
}
