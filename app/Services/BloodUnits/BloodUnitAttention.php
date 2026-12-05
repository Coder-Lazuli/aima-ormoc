<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfVerified;

/**
 * The blood units a facility has to act on, counted per reason. The Our Units sidebar item shows
 * a mark while any reason has a unit, and the matching tab shows its own count. (Units coming to the facility are on Inbound
 * batches, which carries its own mark, R4.2.10.) A new reason is one
 * more entry here; neither the sidebar nor the tabs change.
 *
 * Today's reasons:
 *  - to_discard: every unit this facility holds that is held for discard, or is past its expiration and about to be.
 */
class BloodUnitAttention
{
    /**
     * @return array<string, int>
     */
    public function counts(?BsfVerified $facility): array
    {
        if ($facility === null) {
            return ['to_discard' => 0];
        }

        return [
            // Including a unit past its expiration that the timer has not yet moved to TO_DISCARD, which the list shows as such.
            'to_discard' => BloodUnit::query()
                ->visibleTo($facility->getKey())
                ->where(fn ($discard) => $discard
                    ->where('status', BloodUnitStatus::ToDiscard->value)
                    ->orWhere(fn ($late) => $late->pastDue()))
                ->count(),
        ];
    }

    public function any(?BsfVerified $facility): bool
    {
        return array_sum($this->counts($facility)) > 0;
    }
}
