<?php

namespace App\Actions;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitAction;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1a: take units out of an open batch, which clears their reservation (R4.2.7: a reason is
 * required, since the facility they were set aside for is told why). A unit still in screening can be released, and so
 * can one past its expiration that is awaiting discard. A batch left empty is cancelled.
 */
class ReleaseUnitsFromBatchAction
{
    public function __construct(
        private readonly BatchMembership $batches,
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly IncomingReservationNotifier $notifier,
        private readonly ReleaseLinkedUnitAction $releases,
    ) {}

    /**
     * @param  list<string>  $serialNumbers  units of the batch, by serial number
     * @return Collection<int, BloodUnit> the units released
     */
    public function handle(BloodBatch $batch, array $serialNumbers, BsfStaffAccount $actor, string $reason, ?int $baseVersion = null): Collection
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'notes' => $reason === '' ? 'Say why the units are being released.' : 'The note may not be longer than 2000 characters.',
            ]);
        }

        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Choose the units to release.']);
        }

        return DB::transaction(function () use ($batch, $serialNumbers, $actor, $reason, $baseVersion): Collection {
            $batch = $this->batches->lockedOwn($batch, $actor, [BloodBatchStatus::Open], $baseVersion);

            $units = $batch->units()->whereIn('serial_number', $serialNumbers)->lockForUpdate()->get();

            if ($units->count() !== count($serialNumbers)) {
                throw ValidationException::withMessages(['units' => 'Only units that are in this batch can be released from it.']);
            }

            // Written before the units leave, so an emptied batch's own entry (cancelled) comes after it.
            $batch->timeline()->create([
                'action' => BloodBatchAction::UnitsRemoved,
                'recorded_by' => $actor->getKey(),
                'description' => sprintf('%d %s released.', $units->count(), $units->count() === 1 ? 'unit' : 'units'),
                'notes' => $reason,
                'details' => ['units' => $units->count()],
                'occured_at' => now(),
            ]);

            foreach ($units as $unit) {
                if ($batch->target_kind === BloodBatchTarget::Request) {
                    // A unit of a request batch is linked to a slot: it comes off the request, which reopens the slot.
                    $this->releases->handle($unit, $reason, $actor, notify: false);

                    continue;
                }

                $this->lifecycle->recordInBatch(
                    $unit,
                    BloodUnitAction::ReservationCleared,
                    $actor,
                    $batch->getKey(),
                    ['batch_id' => null],
                    sprintf('Released from batch %s.', $batch->reference()),
                    $reason,
                );
            }

            $batch->refresh();
            $batch->update(['updated_at' => now(), 'updated_by' => $actor->getKey(), 'version' => $batch->version + 1]);

            // A request batch that emptied has already been ended by the unit leaving it.
            if ($batch->status->isActive() && ! $batch->units()->exists()) {
                $this->batches->endEmpty($batch->refresh(), $actor);
            }

            $facility = BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->first();

            if ($facility !== null) {
                $this->notifier->notifyBatchWithdrawn($units, $batch->sender, $facility, 'The sending facility cleared the reservation: '.$reason, $actor, $batch);
            }

            return $units;
        }, 3);
    }
}
