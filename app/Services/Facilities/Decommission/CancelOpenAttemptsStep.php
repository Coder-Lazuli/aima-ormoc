<?php

namespace App\Services\Facilities\Decommission;

use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\Facilities\DecommissionStep;
use App\Services\Facilities\OpenAttemptCanceller;

/**
 * R3.1: a blood bank's open donation attempts end as cancelled by the facility, with a system entry, and the paper
 * requests they created are released (R5.2). Completed donations and their units stay.
 */
class CancelOpenAttemptsStep implements DecommissionStep
{
    public function __construct(private readonly OpenAttemptCanceller $canceller) {}

    public function key(): string
    {
        return 'attempts';
    }

    public function settle(BsfVerified $facility, FacilityDecommission $run): array
    {
        $done = $this->canceller->cancel(
            $facility,
            note: 'The blood bank was decommissioned.',
            reason: 'facility_decommissioned',
            releaseNote: 'The donation that created this request ended: the blood bank was decommissioned.',
        );

        return ['attempts_cancelled' => $done['attempts']];
    }
}
