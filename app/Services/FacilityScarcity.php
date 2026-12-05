<?php

namespace App\Services;

use App\Models\BsfVerified;
use Illuminate\Support\Collection;

/**
 * R5.4 — the scarcity labels for one facility, across all 32 combinations.
 *
 * The composition step between the two things Phase 1 needed separately: the
 * live count ({@see InventoryAvailability}) and the facility's own
 * configuration. It lives here rather than in the Filament table so the same
 * labels can be produced for a peer facility's view (R7.4-AC8) as for the
 * public tier, differing only in the `$facilityFacing` flag.
 *
 * Two queries regardless of combination count: the counts and the thresholds
 * are each read once and joined in PHP. Building a label per combination with
 * its own COUNT would be 32 round trips to render one table.
 */
class FacilityScarcity
{
    public function __construct(
        private readonly InventoryAvailability $availability,
    ) {}

    /**
     * Labels keyed by {@see InventoryAvailability::combinationKey()}.
     *
     * Every configured combination is present, including those with no
     * available units at all — a stockout is exactly the case R5.4 says can
     * never be suppressed, so it must not be the case that goes missing from
     * the map.
     *
     * @return Collection<string, ScarcityLabel>
     */
    public function labelsFor(BsfVerified|int|string $facility, bool $facilityFacing = true): Collection
    {
        $bsfId = $facility instanceof BsfVerified ? $facility->getKey() : $facility;

        $counts = $this->availability->countsByCombination($bsfId);
        $configuration = $this->availability->configuredCombinations($bsfId);

        return $configuration->map(
            fn (array $settings, string $key): ?ScarcityLabel => ScarcityLabel::decide(
                available: $counts->get($key, 0),
                threshold: $settings['threshold'],
                isQuantityPublicView: $settings['isQuantityPublicView'],
                facilityFacing: $facilityFacing,
                alertsEnabled: $settings['alertsEnabled'],
            )
            // filter() only - the combination key is preserved, because a caller
            // asking about one specific combination looks it up by that key.
            // Reindexing here would make a per-combination lookup impossible.
        )->filter();
    }

    /**
     * R5.4-AC7 / R7.4-AC8: the peer view. Counts are shown unconditionally,
     * with no threshold gate, because a coordinating BSF's need to know what
     * a neighbour holds is not something the neighbour gets to hide.
     *
     * @return Collection<string, int>
     */
    public function peerCounts(BsfVerified|int|string $facility): Collection
    {
        $bsfId = $facility instanceof BsfVerified ? $facility->getKey() : $facility;

        return $this->availability->countsByCombination($bsfId);
    }
}
