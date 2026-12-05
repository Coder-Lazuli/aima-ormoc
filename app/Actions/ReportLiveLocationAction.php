<?php

namespace App\Actions;

use App\Models\DonorAccount;
use App\Support\BarangayReference;
use App\Support\PhilippineBounds;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * R2.4, R2.8 — a consenting donor's reported position, reduced to the nearest barangay. The position itself is never
 * stored, returned or audited: one location row per consent holds the barangay and when it was last refreshed. The
 * donor panel and the donor API both call this, with the same position rules.
 *
 * A location is stored at most once an hour per donor (owner, 2026-11-07). While the donor's note exists, a report is
 * accepted and changes nothing, and the donor is told nothing about it. The note is an expiring cache entry that holds
 * no place. Withdrawing consent deletes the consent and the barangay at once (R2.4) and clears the note, so a donor who
 * turns sharing off and on again has the next report stored (owner, 2026-11-16, B144).
 */
class ReportLiveLocationAction
{
    /** How long, in minutes, a stored location holds back the next report. */
    public const MINUTES_BETWEEN_REPORTS = 60;

    public const OUTSIDE_PHILIPPINES = 'Location sharing is available only within the Philippines.';

    /** The cache key of the note that a donor's account reported within the hour. It holds no place. */
    public static function noteKey(string $donorAccountId): string
    {
        return 'live-location:reported:'.$donorAccountId;
    }

    /**
     * The rules for a latitude and longitude, optionally under a key prefix (the donor panel reports `position.latitude`).
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'latitude' => ['required', 'numeric', 'between:'.PhilippineBounds::MIN_LATITUDE.','.PhilippineBounds::MAX_LATITUDE],
            $prefix.'longitude' => ['required', 'numeric', 'between:'.PhilippineBounds::MIN_LONGITUDE.','.PhilippineBounds::MAX_LONGITUDE],
        ];
    }

    /** @return array<string, string> */
    public static function messages(string $prefix = ''): array
    {
        return [
            $prefix.'latitude.between' => self::OUTSIDE_PHILIPPINES,
            $prefix.'longitude.between' => self::OUTSIDE_PHILIPPINES,
        ];
    }

    /**
     * @param  int|null  $consentId  The consent the report was asked for; a report for one that has since been withdrawn
     *                               and re-enabled is dropped. Null means the account's current consent.
     * @return bool Whether the report was accepted: false when there is no current consent or the account is not active.
     *              Accepted does not mean stored: within the hour of the last stored location nothing changes.
     */
    public function handle(DonorAccount $account, float $latitude, float $longitude, ?int $consentId = null): bool
    {
        if (! $account->isActive()) {
            return false;
        }

        return DB::transaction(function () use ($account, $latitude, $longitude, $consentId): bool {
            $consent = $account->liveTrackingConsent()
                ->when($consentId !== null, fn ($query) => $query->whereKey($consentId))
                ->lockForUpdate()
                ->first();

            if ($consent === null) {
                return false;
            }

            if (Cache::has(self::noteKey((string) $account->getKey()))) {
                return true;
            }

            $barangay = BarangayReference::register(BarangayReference::nearest($latitude, $longitude));
            $location = $consent->liveBarangayLocs()->firstOrNew();
            $location->live_barangay_id = $barangay->id;
            $location->setUpdatedAt(now())->save();
            Cache::put(self::noteKey((string) $account->getKey()), true, now()->addMinutes(self::MINUTES_BETWEEN_REPORTS));

            return true;
        });
    }
}
