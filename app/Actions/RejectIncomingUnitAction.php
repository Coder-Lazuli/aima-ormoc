<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStaffRole;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.7: the facility a unit is set aside for refuses it, before any courier is sent for it. The courier is
 * usually the receiving facility's own, so the refusal has to come before the sender hands anything over.
 *
 * Only an administrator of the facility the unit is set aside for, only while the unit is still in the sender's
 * stock, and only with a reason. The reservation ends and the unit is free stock again; the sender is told why.
 * A unit linked to the receiver's own request slot is released through the request's decline (R5.2), which does
 * the same for the slot; after the courier has it, only Confirm receipt and the sender's return remain.
 */
class RejectIncomingUnitAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly DeclineRequestUnitAction $decline,
        private readonly IncomingReservationNotifier $notifier,
    ) {}

    public function handle(BloodUnit $unit, string $reason, BsfStaffAccount $actor, ?int $baseVersion = null, bool $notify = true): BloodUnit
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'reason' => $reason === ''
                    ? 'Say why this unit is not wanted.'
                    : 'The reason may not be longer than 2000 characters.',
            ]);
        }

        return DB::transaction(function () use ($unit, $reason, $actor, $baseVersion, $notify): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);

            $actor->loadMissing('bsfVerified');
            $facility = $actor->bsfVerified;

            if (
                $facility === null
                || ! $actor->isActive()
                || $actor->role !== BsfStaffRole::Administrator->value
                || (int) $unit->destination_bsf_id !== (int) $facility->bsf_id
            ) {
                throw new AuthorizationException('Only an administrator of the facility this unit is set aside for can reject it.');
            }

            // A unit of an open batch may still be in screening: it can be turned down too (R4.2.10).
            $refusable = $unit->status === BloodUnitStatus::Stored
                || ($unit->status === BloodUnitStatus::Quarantined && $unit->batch_id !== null);

            if (! $refusable || (int) $unit->keptBy?->bsf_id === (int) $facility->bsf_id) {
                throw ValidationException::withMessages([
                    'status' => 'This unit is already with a courier, so it can no longer be rejected. Confirm receipt when it arrives.',
                ]);
            }

            if ($unit->request_unit_id !== null) {
                $slot = $unit->requestUnit()->first();

                if ($slot === null || (int) $slot->request?->from_verified_bsf_id !== (int) $facility->getKey()) {
                    throw ValidationException::withMessages([
                        'status' => 'This unit is linked to a request that is not this facility\'s.',
                    ]);
                }

                // The request's own decline releases the slot and the reservation, and tells the sender.
                $this->decline->handle($slot, $reason, $actor, notify: $notify);

                return $unit->refresh();
            }

            // The unit is set aside for this facility by its batch (R4.2.10): it leaves it, which ends the reservation.
            $batchId = $unit->batch_id;

            $unit = $this->lifecycle->recordInBatch(
                $unit,
                BloodUnitAction::ReservationCleared,
                $actor,
                $batchId,
                ['batch_id' => null],
                sprintf('Declined by %s before pickup.', $facility->display_name),
                $reason,
            );

            app(BatchMembership::class)->unitLeft($batchId, null);

            if ($notify) {
                $this->notifier->notifyRejected($unit, $facility, $reason);
            }

            return $unit;
        }, 3);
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
