<?php

namespace App\Services\BloodUnits;

use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use App\Models\User;

/**
 * Which donation attempt a unit came from, for a viewer who may see it. Only the blood bank that
 * recorded the attempt may, so a facility that later holds the unit sees neither the donor nor a
 * link to the attempt. DonationAttemptPolicy::view decides, and with it the rule for a blocked
 * donor's attempt (R2.2). A unit added from outside has no attempt in the system.
 */
class BloodUnitDonation
{
    public function attemptFor(BloodUnit $unit, ?User $viewer): ?DonationAttempt
    {
        if ($viewer === null || $unit->root_id === null) {
            return null;
        }

        // Whichever facility recorded it: inside a panel a plain query is narrowed to the viewer's own.
        $attempt = DonationAttempt::query()
            ->withoutGlobalScopes()
            ->with('donor.profile')
            ->where('collected_blood_id', $unit->root_id)
            ->first();

        return $attempt !== null && $viewer->can('view', $attempt) ? $attempt : null;
    }
}
