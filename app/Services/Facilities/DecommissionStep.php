<?php

namespace App\Services\Facilities;

use App\Models\BsfVerified;
use App\Models\FacilityDecommission;

/** R3.1: one part of a decommission. It settles only what is still unsettled, so it can be run again after a stop. */
interface DecommissionStep
{
    /** A short name that is kept on the run while the step is under way, and in its totals. */
    public function key(): string;

    /**
     * Settles what is left and says what it did, as counts.
     *
     * @return array<string, int>
     */
    public function settle(BsfVerified $facility, FacilityDecommission $run): array;
}
