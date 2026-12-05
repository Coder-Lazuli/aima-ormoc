<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.7: courier handoff, and the two ways it can end.
 *
 * Custody stays with the sender throughout transit - kept_by_verified_bsf is
 * only ever updated by the receiver's confirmation. A failed delivery is
 * therefore simply the sender putting the unit back to STORED; it never changes
 * hands at all.
 */
class TransferBloodUnitAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  bool  $leavesSystem  true when the destination is an unverified
     *                              facility, so the unit leaves the verified
     *                              network entirely (R4.2.7)
     */
    public function dispatch(
        BloodUnit $unit,
        BsfStaffAccount $actor,
        bool $leavesSystem = false,
        ?int $baseVersion = null,
        ?string $notes = null,
        ?string $batchId = null,
    ): BloodUnit {
        $this->expiry->assertUsable($unit);
        $notes = $this->cleanNotes($notes);

        return DB::transaction(function () use ($unit, $actor, $leavesSystem, $baseVersion, $notes, $batchId): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            if ($unit->destination_bsf_id === null) {
                throw ValidationException::withMessages([
                    'destination_bsf_id' => 'Reserve this blood unit for a destination facility before dispatching it.',
                ]);
            }

            // R3.1: a unit already set aside for a facility that has since been suspended waits for it; it is not
            // sent on its way to nobody.
            $destination = BsfVerified::query()->where('bsf_id', $unit->destination_bsf_id)->first();

            if ($destination !== null && $destination->status !== BsfStatus::Active) {
                throw ValidationException::withMessages([
                    'destination_bsf_id' => 'The facility this unit is set aside for is suspended. The unit waits until it is active again.',
                ]);
            }

            // R7.4: what this facility held, as it leaves. Taken before anything changes, and for both
            // kinds of hand-off, so the facility's view of a unit that has left is the same either way.
            BloodUnitCustodySnapshot::capture($unit, now());

            $unit = $this->lifecycle->record(
                $unit,
                BloodUnitAction::Transferred,
                $actor,
                description: $leavesSystem
                    ? 'Handed to a courier for delivery outside the verified network.'
                    : 'Handed to a courier for inter-facility transfer.',
                // Optional: who carried it, how it was packed. The sending facility's own record; not shown to the receiver.
                notes: $notes,
                // Custody deliberately unchanged: it moves only on confirmation.
                statusOverride: $leavesSystem
                    ? BloodUnitStatus::TransferredOutOfSystem
                    : null,
                batchId: $batchId,
            );

            // R5.2: the slot advances with the unit. A standard request goes
            // IN_TRANSIT; an unverified-facility one goes straight to
            // TRANSFERRED_OUT_OF_SYS, which is terminal for that slot.
            $slot = $this->matcher->advanceAfterDispatch($unit, $actor);

            if ($slot !== null) {
                $this->requests->recompute($slot->request, $actor);
            }

            return $unit;
        });
    }

    /**
     * R4.2.7: delivery failed and the unit is physically back with the sender.
     * Custody never changed, so the sender simply re-STOREs it.
     */
    public function returnToSender(BloodUnit $unit, BsfStaffAccount $actor, ?int $baseVersion = null, ?string $notes = null, ?string $batchId = null): BloodUnit
    {
        $notes = $this->cleanNotes($notes);

        return DB::transaction(function () use ($unit, $actor, $baseVersion, $notes, $batchId): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            return $this->lifecycle->record(
                $unit,
                BloodUnitAction::Stored,
                $actor,
                description: 'Delivery failed; unit returned to the sending facility.',
                // Optional: why the delivery failed.
                notes: $notes,
                batchId: $batchId,
            );
        });
    }

    /** A note is optional; blank is none, and it stays within the history entry's limit. */
    private function cleanNotes(?string $notes): ?string
    {
        $notes = $notes === null ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        return $notes === '' ? null : $notes;
    }

    private function assertVersion(BloodUnit $unit, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $unit->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }
}
