<?php

namespace App\Services\Facilities\Decommission;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Services\Facilities\DecommissionStep;
use Illuminate\Support\Facades\DB;

/**
 * R3.1: what becomes of the units. Held by the facility: Processing are discarded; Quarantined and Stored (a reservation,
 * whoever it was for, cleared first) and those on their way from it are transferred out of the system (nobody there can
 * record a failed delivery, so a unit its receiver refuses could not be recovered); To discard stay in its custody; issued
 * ones are untouched. Held elsewhere: a unit on its way to it goes back to the sender (out of
 * the system if the sender is decommissioned too), and one reserved for it has the reservation cleared.
 *
 * Every write is a system entry (no staff member), and a unit linked to a request slot releases the slot first.
 */
class SettleUnitsStep implements DecommissionStep
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitExpiry $expiry,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly IncomingReservationNotifier $incoming,
        private readonly BatchMembership $batches,
    ) {}

    public function key(): string
    {
        return 'units';
    }

    public function settle(BsfVerified $facility, FacilityDecommission $run): array
    {
        $done = ['discarded' => 0, 'transferred_out' => 0, 'reservations_cleared' => 0, 'returned_to_sender' => 0];
        $name = (string) $facility->display_name;

        // Held by the facility.
        $held = BloodUnit::query()->withoutGlobalScopes()
            ->where('kept_by_verified_bsf', $facility->getKey())
            ->whereIn('status', [BloodUnitStatus::Processing->value, BloodUnitStatus::Quarantined->value, BloodUnitStatus::Stored->value, BloodUnitStatus::InTransit->value])
            ->orderBy('serial_number')
            ->pluck('serial_number');

        foreach ($held as $serial) {
            DB::transaction(function () use ($serial, $name, &$done): void {
                $unit = $this->lock($serial);

                if ($unit === null || ! in_array($unit->status, [BloodUnitStatus::Processing, BloodUnitStatus::Quarantined, BloodUnitStatus::Stored, BloodUnitStatus::InTransit], true)) {
                    return;
                }

                $reason = "The facility holding the blood unit, {$name}, was decommissioned.";

                // Who it was on its way to, before releasing its slot clears that.
                $receiver = $unit->status === BloodUnitStatus::InTransit && $unit->destination_bsf_id !== null
                    ? BsfVerified::query()->where('bsf_id', $unit->destination_bsf_id)->first()
                    : null;

                // The slot it was linked to goes back to pending for another unit.
                $this->expiry->releaseLinkedSlot($unit, $reason);
                $unit->refresh();

                // On its way from it: the facility it was going to hears it will not be coming from here, and takes the unit
                // back through Add external unit if it does arrive.
                if ($unit->status === BloodUnitStatus::InTransit) {
                    $this->transferOut($unit, $name);
                    $done['transferred_out']++;

                    if ($receiver !== null) {
                        $this->incoming->notifyWithdrawn($unit, $receiver, "The sending facility, {$name}, was decommissioned. If the unit arrives, record it with Add external unit.");
                    }

                    return;
                }

                if ($unit->status === BloodUnitStatus::Processing) {
                    $this->lifecycle->record(
                        $unit,
                        BloodUnitAction::Discarded,
                        null,
                        attributes: [],
                        description: "Discarded while processing: {$name} was decommissioned.",
                    );
                    $done['discarded']++;

                    return;
                }

                if ($unit->status === BloodUnitStatus::Stored && $unit->destination_bsf_id !== null) {
                    $reservedFor = BsfVerified::query()->where('bsf_id', $unit->destination_bsf_id)->first();
                    $batchId = $unit->batch_id;

                    $unit = $this->lifecycle->record(
                        $unit,
                        BloodUnitAction::ReservationCleared,
                        null,
                        attributes: $batchId === null ? [] : ['batch_id' => null],
                        description: "Reservation cleared: {$name} was decommissioned.",
                        batchId: $batchId,
                    );
                    $this->batches->unitLeft($batchId, null);
                    $done['reservations_cleared']++;

                    // The facility it was set aside for hears it will not come.
                    if ($reservedFor !== null) {
                        $this->incoming->notifyWithdrawn($unit, $reservedFor, "The sending facility, {$name}, was decommissioned.");
                    }
                }

                $this->transferOut($unit, $name);
                $done['transferred_out']++;
            });
        }

        // Held elsewhere, set aside for it or on its way to it.
        $coming = BloodUnit::query()->withoutGlobalScopes()
            ->setAsideFor($facility->bsf_id)
            ->where('kept_by_verified_bsf', '!=', $facility->getKey())
            // A unit still in screening may be set aside too, in a batch for it (R4.2.10).
            ->whereIn('status', [BloodUnitStatus::Quarantined->value, BloodUnitStatus::Stored->value, BloodUnitStatus::InTransit->value])
            ->orderBy('serial_number')
            ->pluck('serial_number');

        foreach ($coming as $serial) {
            DB::transaction(function () use ($serial, $name, &$done): void {
                $unit = $this->lock($serial);

                if ($unit === null || $unit->destination_bsf_id === null) {
                    return;
                }

                $reason = "The facility the blood unit was set aside for, {$name}, was decommissioned.";
                $slot = $unit->request_unit_id === null ? null : $unit->requestUnit()->lockForUpdate()->first();

                if ($slot !== null) {
                    $request = $slot->request()->first();

                    // Its request is cancelled with it, not reopened: the requesting facility is gone.
                    $this->matcher->unlinkSlot($slot, $unit, RequestUnitAction::RequesterCancelled, null, $reason);

                    if ($request !== null) {
                        $this->requests->recompute($request);
                    }

                    $unit->refresh();
                }

                if ($unit->status === BloodUnitStatus::InTransit) {
                    $sender = BsfVerified::query()->find($unit->kept_by_verified_bsf);

                    if ($sender?->status === BsfStatus::Decommissioned) {
                        $this->transferOut($unit, (string) $sender->display_name);
                        $done['transferred_out']++;

                        return;
                    }

                    $batchId = $unit->batch_id;

                    $this->lifecycle->record(
                        $unit,
                        BloodUnitAction::Stored,
                        null,
                        attributes: $batchId === null ? [] : ['batch_id' => null],
                        description: "Returned to the sending facility: {$name}, the facility it was on its way to, was decommissioned.",
                        batchId: $batchId,
                    );
                    // R4.2.10: the batch a courier had closes with its last unit.
                    $this->batches->unitLeft($batchId, null);
                    $done['returned_to_sender']++;

                    return;
                }

                // R4.2.10: out of its batch too, which is cancelled when none is left. A unit still in screening is written
                // as a batch event, since the plain reservation entries are for stored units alone.
                $batchId = $unit->batch_id;

                $this->lifecycle->recordInBatch(
                    $unit,
                    BloodUnitAction::ReservationCleared,
                    null,
                    $batchId,
                    $batchId === null ? [] : ['batch_id' => null],
                    "Reservation cleared: {$name}, the facility it was set aside for, was decommissioned.",
                );
                $this->batches->unitLeft($batchId, null);
                $done['reservations_cleared']++;
            });
        }

        return $done;
    }

    private function lock(string $serial): ?BloodUnit
    {
        return BloodUnit::query()->withoutGlobalScopes()->whereKey($serial)->lockForUpdate()->first();
    }

    /**
     * Out of the system with no destination: the unit's own record stays, so any verified facility can take it back
     * through Add external unit. The holder's view is kept as it stood (R7.4).
     */
    private function transferOut(BloodUnit $unit, string $facilityName): void
    {
        BloodUnitCustodySnapshot::capture($unit, now());

        // R4.2.10: and out of the batch it was in, which ends when none is left.
        $batchId = $unit->batch_id;

        $unit->update([
            'status' => BloodUnitStatus::TransferredOutOfSystem,
            ...($batchId === null ? [] : ['batch_id' => null]),
            'updated_at' => now(),
            'version' => $unit->version + 1,
        ]);

        $unit->timeline()->create([
            'action' => BloodUnitAction::Transferred,
            'recorded_by' => null,
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => "Transferred out of the system: {$facilityName} was decommissioned.",
            'notes' => null,
            'occured_at' => now(),
            'batch_id' => $batchId,
        ]);

        $this->batches->unitLeft($batchId, null);
    }
}
