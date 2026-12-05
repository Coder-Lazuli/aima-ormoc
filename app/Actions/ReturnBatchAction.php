<?php

namespace App\Actions;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodBatch;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1a: delivery failed and the whole batch is back with the sender ("Not delivered, return to
 * stock", R4.2.7). Custody never changed, so each unit still in the batch is stored again by the sender, and its reservation
 * ends: the units are free stock and can go in a new batch. The batch is closed, and the facility it was for is told. A unit
 * the receiver had already taken or declined is no longer in the batch and is not touched. (Marking single units returned by
 * scanning them back in is left for later.)
 */
class ReturnBatchAction
{
    public function __construct(
        private readonly BatchMembership $batches,
        private readonly TransferBloodUnitAction $transfers,
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly IncomingReservationNotifier $notifier,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    public function handle(BloodBatch $batch, BsfStaffAccount $actor, ?int $baseVersion = null, ?string $notes = null): BloodBatch
    {
        $notes = $notes === null ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        return DB::transaction(function () use ($batch, $actor, $baseVersion, $notes): BloodBatch {
            $batch = $this->batches->lockedOwn($batch, $actor, [BloodBatchStatus::InTransit], $baseVersion);

            $units = $batch->units()->where('status', BloodUnitStatus::InTransit->value)->lockForUpdate()->get();

            if ($units->isEmpty()) {
                throw ValidationException::withMessages(['batch' => 'No unit of this batch is still with the courier.']);
            }

            // The batch is closed as Returned first: a request unit coming off its slot below would otherwise end the batch
            // as received or turned down when the last one leaves, and the history would read Closed, then Returned.
            $count = $units->count();

            $batch->update([
                'status' => BloodBatchStatus::Closed->value,
                'closed_at' => now(),
                'updated_at' => now(),
                'updated_by' => $actor->getKey(),
                'version' => $batch->version + 1,
            ]);

            $batch->timeline()->create([
                'action' => BloodBatchAction::Returned,
                'recorded_by' => $actor->getKey(),
                'description' => sprintf('Delivery failed: %d %s returned to stock.', $count, $count === 1 ? 'unit' : 'units'),
                'notes' => $notes,
                'details' => ['units' => $count],
                'occured_at' => now(),
            ]);

            foreach ($units as $unit) {
                $slot = $unit->request_unit_id === null ? null : $unit->requestUnit()->lockForUpdate()->first();
                $stored = $this->transfers->returnToSender($unit, $actor, notes: $notes, batchId: $batch->getKey());

                if ($slot !== null) {
                    // A unit of a request batch comes off the request, which reopens the slot; that also frees the unit.
                    $this->matcher->unlinkSlot($slot, $stored, RequestUnitAction::UnitRejected, $actor, 'The delivery failed and the unit was returned to stock.', notify: false);
                    $this->requests->recompute($slot->request()->firstOrFail(), $actor);
                } else {
                    $this->lifecycle->recordInBatch(
                        $stored,
                        BloodUnitAction::ReservationCleared,
                        $actor,
                        $batch->getKey(),
                        ['batch_id' => null],
                        sprintf('Returned with batch %s: the reservation ended.', $batch->reference()),
                    );
                }

                // R4.2.8: the clock does not reach a unit in transit, so one that expired on the way is settled now that it is back
                // with the sender: held for discard at once, its entry dated at its expiration, not stored past it until a sweep.
                $this->expiry->settle($stored->refresh());
            }

            $facility = BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->first();

            if ($facility !== null) {
                $this->notifier->notifyBatchWithdrawn($units, $batch->sender, $facility, 'The delivery failed and the units were returned to stock.', $actor, $batch);
            }

            return $batch->refresh();
        }, 3);
    }
}
