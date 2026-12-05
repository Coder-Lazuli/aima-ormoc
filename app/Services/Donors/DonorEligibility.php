<?php

namespace App\Services\Donors;

use App\Enums\DonationAction;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the donor-facing reminders need to know about a donor's eligibility.
 *
 * The date itself is not worked out here: "eligible" has one definition in the system
 * (`DonorStanding`, built by `Donor::standing()`, R6.3), by date and from the `ended_at` of the
 * last completed donation, and this class only asks it. What stays here is the timeline entry of
 * the last donation, which a reminder is keyed on so one donation's reminders are never sent twice.
 */
class DonorEligibility
{
    public function lastDonation(Donor $donor): ?DonationAttemptTimeline
    {
        return DonationAttemptTimeline::query()
            ->select(['id', 'occured_at'])
            ->whereHas('donationAttempt', fn (Builder $query): Builder => $query->where('donor_id', $donor->id))
            ->where('action', DonationAction::Donated)
            ->orderByDesc('occured_at')->orderByDesc('id')
            ->first();
    }

    /**
     * The first day the donor may donate again, or null when no date applies: a lasting
     * deferral that only a lift ends, or a donor with no interval and no deferral to wait out.
     */
    public function eligibleOn(Donor $donor): ?CarbonImmutable
    {
        return $donor->standing()->earliestEligibleOn();
    }
}
