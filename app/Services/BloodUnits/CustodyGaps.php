<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Models\BloodUnitTimeline;
use Illuminate\Support\Carbon;

/**
 * R7.4: a facility sees a unit's timeline only for the periods it held the unit, so a unit that
 * leaves and comes back (A to B and back to A) shows a gap. This says where the gaps are, from the
 * facility's own entries alone: each hand-over to a courier starts one, and the facility's next
 * entry for the unit ends it. It says nothing of where the unit was, or for whom.
 */
class CustodyGaps
{
    /**
     * @return list<array{from: Carbon, until: Carbon|null}>
     */
    public function forFacility(string $bloodId, int $facilityId): array
    {
        $entries = BloodUnitTimeline::query()
            ->visibleToFacility($facilityId)
            ->where('blood_id', $bloodId)
            ->orderBy('occured_at')
            ->orderBy('id')
            ->get();

        $gaps = [];

        foreach ($entries as $index => $entry) {
            if ($entry->action === BloodUnitAction::Transferred) {
                $gaps[] = ['from' => $entry->occured_at, 'until' => $entries->get($index + 1)?->occured_at];
            }
        }

        return $gaps;
    }

    /**
     * The gaps as lines of text for a page.
     *
     * @return list<string>
     */
    public function lines(string $bloodId, int $facilityId): array
    {
        return array_map(
            fn (array $gap): string => $gap['until'] === null
                ? 'Since '.$gap['from']->format('M j, Y g:i A')
                : $gap['from']->format('M j, Y g:i A').' to '.$gap['until']->format('M j, Y g:i A'),
            $this->forFacility($bloodId, $facilityId),
        );
    }
}
