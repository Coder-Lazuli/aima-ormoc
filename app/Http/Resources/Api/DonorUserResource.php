<?php

namespace App\Http\Resources\Api;

use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in donor as the app sees them (R4.3, R6.3). The date they may give again and the donation count come from
 * the same readers the donor panel uses, so the two never state different dates.
 *
 * @mixin User
 */
class DonorUserResource extends JsonResource
{
    /** The user sits under `user`, as the session responses have always carried it. */
    public static $wrap = 'user';

    /**
     * @return array{id: int, email: ?string, first_name: string, last_name: string, display_name: string, donor_id: ?string, blood_type: ?string, total_donations: int, first_donation_on: ?string, last_donation_on: ?string, next_donation: string, eligible_date: ?string, eligibility_status: string, live_location_consented: bool, active_status: ?string, termsconditions_consented: bool, require_pw_change: bool}
     */
    public function toArray(Request $request): array
    {
        $donor = $this->donor;
        $donorAccount = $this->donorAccount;
        // One read gives the donation count and the state, the same ones the donor panel's home shows.
        $stats = app(DonorSelfServiceRead::class)->stats($this->resource);
        $firstName = $this->profile?->first_name ?? '';
        $lastName = $this->profile?->last_name ?? '';

        $bloodType = null;
        if ($donor?->blood_type) {
            $bloodType = $donor->blood_type.($donor->rh_factor === 'NEGATIVE' ? '-' : '+');
        }

        return [
            'id' => $this->id,
            'email' => $this->emailContact?->contact ?? $this->email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'display_name' => trim("{$firstName} {$lastName}"),
            'donor_id' => $donorAccount?->id,
            /** @var string|null Null until a blood type has been recorded for the donor. */
            'blood_type' => $bloodType,
            'total_donations' => (int) $stats['total_donated'],
            /** @var string|null The day of the first donation recorded here, as the donor panel's donation record shows it; null before any. */
            'first_donation_on' => $stats['first_donated_on'],
            /** @var string|null The day of the last donation recorded here; null before any. */
            'last_donation_on' => $stats['last_donated_on'],
            /** What comes next, in the donor panel's Overview wording, for example `Ready for screening`. Staff screening decides whether a donation goes ahead. */
            'next_donation' => DonorSelfServiceRead::nextDonation($stats),
            'eligible_date' => $donor?->standing()->earliestEligibleOn()?->toDateString(),
            /** @var string One of `first_donation`, `waiting` (until `eligible_date`), `eligible`, `deferred`, or `age_limit` (past the oldest age to donate, R4.1), as the donor panel's home names it. */
            'eligibility_status' => $stats['eligibility_status'],
            'live_location_consented' => $donorAccount?->liveTrackingConsent()->exists() ?? false,
            'active_status' => $donorAccount?->active_status?->value,
            // Sent back when leaving donor access, so a change made elsewhere in the meantime is a conflict (OCC).
            'donor_access_version' => (int) $donorAccount?->version,
            'termsconditions_consented' => (bool) $this->termsconditions_consented,
            'require_pw_change' => (bool) $this->require_pw_change,
        ];
    }
}
