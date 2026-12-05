<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BloodUnitAttention;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2, R7.4: the Our Units page is one list in tabs, limited to units this facility holds (R7.4's custodian scope), and
 * to the units it has handed over, which only the Transferred tab reads. Units on their way to it are on Inbound batches
 * (R4.2.10), and those it is sending are on Outbound batches.
 *
 * The page's base query is held-or-handed-over (`base()`), so a tab that is missing or unknown can show no more than
 * these do, and each tab narrows from there.
 */
class BloodUnitTabs
{
    /**
     * @param  Builder<BloodUnit>  $query
     * @return Builder<BloodUnit>
     */
    public static function base(Builder $query, ?BsfVerified $facility): Builder
    {
        if ($facility === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn (Builder $inner): Builder => $inner
            ->where('kept_by_verified_bsf', $facility->getKey())
            // A unit it has handed over: only the Transferred tab reads it, and from the facility's own snapshot.
            ->orWhereHas('custodySnapshots', fn (Builder $snapshot): Builder => $snapshot->where('bsf_verified_id', $facility->getKey())));
    }

    /**
     * The Quarantined and processing tab's units: held, not past due. Public so the reports (R7.8) count the same units.
     *
     * @param  Builder<BloodUnit>  $query
     * @return Builder<BloodUnit>
     */
    public static function quarantinedProcessing(Builder $query, int|string $facilityId): Builder
    {
        return $query->where('kept_by_verified_bsf', $facilityId)
            ->notPastDue()
            ->whereIn('status', [BloodUnitStatus::Quarantined->value, BloodUnitStatus::Processing->value]);
    }

    /**
     * The Stored tab's units: held, on the shelf, not reserved for another facility.
     *
     * @param  Builder<BloodUnit>  $query
     * @return Builder<BloodUnit>
     */
    public static function stored(Builder $query, int|string $facilityId): Builder
    {
        return $query->where('kept_by_verified_bsf', $facilityId)
            ->notPastDue()
            ->where('status', BloodUnitStatus::Stored->value)
            ->whereNot(fn (Builder $others): Builder => $others->reservedForOthers($facilityId));
    }

    /**
     * The To discard tab's units: held for discard, including a unit past its expiration that the timer has not yet
     * moved there.
     *
     * @param  Builder<BloodUnit>  $query
     * @return Builder<BloodUnit>
     */
    public static function toDiscard(Builder $query, int|string $facilityId): Builder
    {
        return $query->where('kept_by_verified_bsf', $facilityId)
            ->where(fn (Builder $discard): Builder => $discard
                ->where('status', BloodUnitStatus::ToDiscard->value)
                ->orWhere(fn (Builder $late): Builder => $late->pastDue()));
    }

    /**
     * @return array<string, Tab>
     */
    public static function forFacility(?BsfVerified $facility): array
    {
        if ($facility === null) {
            return [];
        }

        $id = $facility->getKey();
        $held = fn (Builder $query): Builder => $query->where('kept_by_verified_bsf', $id);
        $counts = app(BloodUnitAttention::class)->counts($facility);

        return [
            // A unit sent outside the network is on the Transferred tab, as one that has left.
            'all' => Tab::make('All')
                ->modifyQueryUsing(fn (Builder $query): Builder => $held($query)
                    ->where('status', '!=', BloodUnitStatus::TransferredOutOfSystem->value)),

            'quarantined_processing' => Tab::make('Quarantined and processing')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::quarantinedProcessing($query, $id)),

            // Reserved for one of the facility's own requests stays here, marked; reserved for anyone else is in a batch.
            'stored' => Tab::make('Stored')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::stored($query, $id)),

            // Units this facility handed over and no longer holds, and units it sent outside the network: all of
            // them shown as they were when they left (R7.4). Whether one has come back is not shown.
            'transferred' => Tab::make('Transferred')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereHas('custodySnapshots', fn (Builder $snapshot): Builder => $snapshot->where('bsf_verified_id', $id))
                    ->where(fn (Builder $away): Builder => $away
                        ->where('kept_by_verified_bsf', '!=', $id)
                        ->orWhere('status', BloodUnitStatus::TransferredOutOfSystem->value))),

            'to_discard' => Tab::make('To discard')
                ->badge($counts['to_discard'] > 0 ? $counts['to_discard'] : null)
                ->badgeColor('danger')
                // Held for discard, including a unit past its expiration that the timer has not yet moved here.
                ->modifyQueryUsing(fn (Builder $query): Builder => self::toDiscard($query, $id)),

            // They can't be used any more: given out, discarded, or turned into components.
            'terminal' => Tab::make('Terminal')
                ->modifyQueryUsing(fn (Builder $query): Builder => $held($query)
                    ->whereIn('status', [
                        BloodUnitStatus::Issued->value,
                        BloodUnitStatus::IssuedUnreturned->value,
                        BloodUnitStatus::Discarded->value,
                        BloodUnitStatus::ProcessedToComponent->value,
                    ])),
        ];
    }
}
