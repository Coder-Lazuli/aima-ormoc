<?php

namespace App\Services;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfScarcitySetting;
use App\Models\BsfScarcityThreshold;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R5.4 / R7.4 — the available-quantity count, in one place.
 *
 * Two requirements need the same number and disagree about who may see it:
 *
 *  - R5.4 governs the public/donor-facing scarcity label, where the exact
 *    count is hidden above the facility's own configured threshold unless it
 *    has opted into `is_quantity_public_view`.
 *  - R7.4-AC8 governs what one verified BSF sees of another's inventory:
 *    unconditionally, with no threshold gate at all.
 *
 * Those are *visibility* policies, not different data. So there is one query
 * here and the policy lives at the call site, which is what stops the two
 * requirements drifting into two different counts of the same shelf.
 *
 * The predicate is the one R5.4/R7.4 both spell out: STORED at the facility,
 * reserved in neither direction.
 */
class InventoryAvailability
{
    /**
     * Available units per (type, rh_factor, component) at one facility, keyed
     * by {@see combinationKey()}.
     *
     * Combinations with nothing available are simply absent from the map -
     * zero is the absence of a row, and every caller treats a missing key the
     * same as it would treat a 0.
     *
     * @return Collection<string, int>
     */
    public function countsByCombination(int|string $bsfVerifiedId): Collection
    {
        return $this->query($bsfVerifiedId)
            ->selectRaw('type, rh_factor, component, COUNT(*) as available')
            ->groupBy('type', 'rh_factor', 'component')
            ->get()
            ->mapWithKeys(fn (BloodUnit $row): array => [
                BsfScarcityThreshold::combinationKeyFor(
                    (string) $row->type,
                    (string) $row->rh_factor,
                    (string) $row->component,
                ) => (int) $row->getAttribute('available'),
            ]);
    }

    /**
     * The same counts for several facilities in one query, for a page that shows the network
     * at once. Keyed by facility id, then by {@see combinationKey()}; a facility with nothing
     * available is present with an empty map.
     *
     * @param  list<int|string>  $bsfVerifiedIds
     * @return Collection<int, Collection<string, int>>
     */
    public function countsForFacilities(array $bsfVerifiedIds): Collection
    {
        $rows = $this->base()
            ->whereIn('kept_by_verified_bsf', $bsfVerifiedIds)
            ->selectRaw('kept_by_verified_bsf, type, rh_factor, component, COUNT(*) as available')
            ->groupBy('kept_by_verified_bsf', 'type', 'rh_factor', 'component')
            ->get()
            ->groupBy(fn (BloodUnit $row): int => (int) $row->kept_by_verified_bsf);

        return collect($bsfVerifiedIds)->mapWithKeys(fn (int|string $id): array => [
            (int) $id => ($rows->get((int) $id) ?? collect())->mapWithKeys(fn (BloodUnit $row): array => [
                BsfScarcityThreshold::combinationKeyFor(
                    (string) $row->type,
                    (string) $row->rh_factor,
                    (string) $row->component,
                ) => (int) $row->getAttribute('available'),
            ]),
        ]);
    }

    /**
     * Available units for one exact combination. Zero when the combination has
     * no available stock, which is a normal answer rather than a missing one.
     */
    public function countForCombination(
        int|string $bsfVerifiedId,
        string $type,
        string $rhFactor,
        string $component,
    ): int {
        return $this->query($bsfVerifiedId)
            ->where('type', $type)
            ->where('rh_factor', $rhFactor)
            ->where('component', $component)
            ->count();
    }

    /**
     * The label inputs for every combination a facility has configured.
     *
     * Returned as a map of combination key => [threshold, public view flag,
     * alerts flag], so a caller assembling labels needs no join of its own and
     * cannot accidentally read a threshold from a different combination's row.
     * The public-count flag is facility-wide and the alerts flag is per
     * component; both come from the one settings row.
     *
     * @return Collection<string, array{threshold: int, isQuantityPublicView: bool, alertsEnabled: bool}>
     */
    public function configuredCombinations(int|string $bsfVerifiedId): Collection
    {
        $settings = BsfScarcitySetting::query()->where('bsf_verified_id', $bsfVerifiedId)->first();

        return BsfScarcityThreshold::query()
            ->where('bsf_verified_id', $bsfVerifiedId)
            ->get()
            ->mapWithKeys(fn (BsfScarcityThreshold $row): array => [
                $row->combinationKey() => [
                    'threshold' => $row->threshold,
                    'isQuantityPublicView' => (bool) $settings?->is_quantity_public_view,
                    'alertsEnabled' => $settings?->alertsEnabledFor($row->component) ?? true,
                ],
            ]);
    }

    /**
     * The units behind the count: what a facility holds that is on the shelf and unreserved. The one rule
     * for what can be reserved (R4.2.7), so the reserve button, its picker and the count cannot disagree.
     *
     * @return Builder<BloodUnit>
     */
    public function availableUnits(int|string $bsfVerifiedId): Builder
    {
        return $this->query($bsfVerifiedId);
    }

    /**
     * R5.4-TAC1 / R7.4-TAC2, stated once: a unit counts only when it is
     * genuinely on the shelf and unreserved in either direction.
     *
     * Filament's tenancy global scope is deliberately bypassed. This query is
     * explicitly cross-facility — it is how one BSF reads a peer's stock — so
     * a panel-scoped model would otherwise silently return the viewer's own
     * inventory and report a perfectly plausible wrong number.
     */
    private function query(int|string $bsfVerifiedId): Builder
    {
        return $this->base()->where('kept_by_verified_bsf', $bsfVerifiedId);
    }

    private function base(): Builder
    {
        return BloodUnit::query()
            ->withoutGlobalScopes()
            ->where('status', BloodUnitStatus::Stored->value)
            // R4.2.8: a unit past its expiration is not available, even in the
            // moments before it has been settled.
            ->where('expiration', '>', now())
            ->whereNull('batch_id')
            ->whereNull('request_unit_id');
    }
}
