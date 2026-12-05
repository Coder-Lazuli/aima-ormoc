<?php

namespace App\Support;

use App\Enums\DonationSearchBlocker;
use App\Enums\ProfileBlockStatus;
use App\Models\Donor;
use App\Models\Profile;

/**
 * One person found by the donation-attempt search: the profile, their donor
 * record if they have one, and the reason they cannot be picked (null when
 * they can). A blocked profile (R2.2) is found and can be picked; the wizard
 * tells staff that taking part counts as the person's consent to unblock.
 */
final readonly class DonationProfileMatch
{
    public function __construct(
        public Profile $profile,
        public ?Donor $donor,
        public ?DonationSearchBlocker $blocker,
    ) {}

    public function isSelectable(): bool
    {
        return $this->blocker === null;
    }

    public function isBlocked(): bool
    {
        return $this->profile->block_status === ProfileBlockStatus::Blocked;
    }
}
