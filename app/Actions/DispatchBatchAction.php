<?php

namespace App\Actions;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Support\ShortCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1a: the sender hands a whole batch to the courier. Each unit is handed over as R4.2.7 says
 * (a custody snapshot, a TRANSFERRED entry naming the batch, custody unchanged until the receiver confirms), and from then
 * on the sender cannot change the batch. A batch is refused while any unit in it is not stored yet: each is released or
 * moved first. For a facility outside the network the units leave the system and the batch is closed at the handoff, since
 * nobody here receives it.
 */
class DispatchBatchAction
{
    public function __construct(
        private readonly BatchMembership $batches,
        private readonly TransferBloodUnitAction $transfers,
    ) {}

    public function handle(BloodBatch $batch, BsfStaffAccount $actor, ?int $baseVersion = null, ?string $notes = null): BloodBatch
    {
        $notes = $notes === null ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        return DB::transaction(function () use ($batch, $actor, $baseVersion, $notes): BloodBatch {
            $batch = $this->batches->lockedOwn($batch, $actor, [BloodBatchStatus::Open], $baseVersion);

            $units = $batch->units()->lockForUpdate()->get();

            if ($units->isEmpty()) {
                throw ValidationException::withMessages(['batch' => 'There is no unit in this batch to hand over.']);
            }

            $this->assertAllStored($units);

            $verified = BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->first();

            // R3.1: nothing is sent to a facility that is suspended; the batch waits for it.
            if ($verified !== null && $verified->status !== BsfStatus::Active) {
                throw ValidationException::withMessages(['batch' => 'The facility this batch is for is suspended. It waits until the facility is active again.']);
            }

            $leavesSystem = $verified === null;

            foreach ($units as $unit) {
                $this->transfers->dispatch($unit, $actor, $leavesSystem, notes: $notes, batchId: $batch->getKey());
            }

            $batch->update([
                'status' => $leavesSystem ? BloodBatchStatus::Closed->value : BloodBatchStatus::InTransit->value,
                'dispatched_at' => now(),
                'dispatched_by' => $actor->getKey(),
                'closed_at' => $leavesSystem ? now() : null,
                'updated_at' => now(),
                'updated_by' => $actor->getKey(),
                'version' => $batch->version + 1,
            ]);

            $count = $units->count();

            $batch->timeline()->create([
                'action' => BloodBatchAction::Dispatched,
                'recorded_by' => $actor->getKey(),
                'description' => sprintf(
                    $leavesSystem
                        ? '%d %s handed to a courier for delivery outside the verified network.'
                        : '%d %s handed to a courier.',
                    $count,
                    $count === 1 ? 'unit' : 'units',
                ),
                'notes' => $notes,
                'details' => ['units' => $count],
                'occured_at' => now(),
            ]);

            if ($leavesSystem) {
                $batch->timeline()->create([
                    'action' => BloodBatchAction::Closed,
                    'recorded_by' => $actor->getKey(),
                    'description' => 'Batch closed: the units left the verified network with the courier.',
                    'occured_at' => now(),
                ]);
            }

            return $batch->refresh();
        }, 3);
    }

    /**
     * A batch goes to the courier whole: a unit still in screening, or one that has since expired, must be released or moved
     * first, and the refusal names them.
     *
     * @param  Collection<int, BloodUnit>  $units
     */
    private function assertAllStored($units): void
    {
        $screening = $units->filter(fn (BloodUnit $unit): bool => $unit->status === BloodUnitStatus::Quarantined);
        $gone = $units->filter(fn (BloodUnit $unit): bool => ! in_array($unit->status, [BloodUnitStatus::Stored, BloodUnitStatus::Quarantined], true));

        if ($screening->isEmpty() && $gone->isEmpty()) {
            return;
        }

        $messages = [];

        if ($screening->isNotEmpty()) {
            $messages[] = sprintf(
                '%d %s still in screening (%s): release or move %s first.',
                $screening->count(),
                $screening->count() === 1 ? 'unit is' : 'units are',
                $screening->map(fn (BloodUnit $unit): string => ShortCode::of((string) $unit->getKey()))->implode(', '),
                $screening->count() === 1 ? 'it' : 'them',
            );
        }

        if ($gone->isNotEmpty()) {
            $messages[] = sprintf(
                '%d %s no longer in stock (%s): release %s first.',
                $gone->count(),
                $gone->count() === 1 ? 'unit is' : 'units are',
                $gone->map(fn (BloodUnit $unit): string => ShortCode::of((string) $unit->getKey()).', '.strtolower($unit->status->getLabel()))->implode('; '),
                $gone->count() === 1 ? 'it' : 'them',
            );
        }

        throw ValidationException::withMessages(['units' => $messages]);
    }
}
