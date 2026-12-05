<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.2: a slot is no longer needed, and staff say why.
 *
 * Three reasons, one action, because the requirement gives them one outcome:
 * `status = CANCELLED`. They are kept apart so the domain log records which of
 * the three it was — the slot status alone could not tell a requester changing
 * their mind from a donor falling out.
 *
 * Only an administrator of the requesting facility closes a slot: it is that
 * facility's own request. A facility sending a unit for it can only take its unit
 * back (release), which reopens the slot. Staff give a free-text reason; the
 * reason's code stays one of the three so the domain log records which it was.
 *
 * A cancelled slot is detached from whatever unit sat on it. v13 spells the
 * unlink mechanics out for REQUESTER_DECLINED and not for cancellation, but
 * R4.2.2 answers the same question for the identical situation — a unit that
 * looks request-associated and will never be applied to that request — and
 * resolves it by fully untagging, with provenance preserved on the donation
 * attempt. A unit left on a dead slot would drop out of the available-inventory
 * count and read as "Reserved" forever, which is the in-between state R4.2.2
 * says to avoid. On a slot with no unit this is simply a no-op.
 */
class CancelRequestUnitAction
{
    public function __construct(
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodRequestStatusRecomputer $requests,
    ) {}

    public function handle(
        BloodRequestUnit $slot,
        RequestUnitAction $reason,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        ?string $note = null,
    ): BloodRequestUnit {
        if (! $reason->isCancellation()) {
            throw ValidationException::withMessages([
                'reason' => 'A slot is cancelled with a sender cancellation, a requester cancellation, or a donor failure.',
            ]);
        }

        $note = $note === null ? null : trim($note);

        if ($note !== null && mb_strlen($note) > 2000) {
            throw ValidationException::withMessages(['reason' => 'The reason may not be longer than 2000 characters.']);
        }

        // What the slot's history says: what staff wrote, or the reason's own wording when nobody wrote anything.
        $says = $note === null || $note === '' ? $reason->getLabel().'.' : $note;

        return DB::transaction(function () use ($slot, $reason, $actor, $baseVersion, $says): BloodRequestUnit {
            $slot = BloodRequestUnit::query()
                ->whereKey($slot->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($slot, $baseVersion);

            $request = $slot->request()->firstOrFail();
            $this->assertMayCancel($slot, $actor);

            // R5.1: already-issued slots are unaffected by a cancellation. A slot
            // whose unit is in transit or already out of the system has nothing
            // left to cancel either - the unit is past the point of release.
            if (in_array($slot->status, [
                RequestUnitStatus::Issued,
                RequestUnitStatus::Cancelled,
                RequestUnitStatus::InTransit,
                RequestUnitStatus::TransferredOutOfSys,
            ], true)) {
                throw ValidationException::withMessages([
                    'request_unit_id' => sprintf('A slot that is %s can no longer be cancelled.', $slot->status->getLabel()),
                ]);
            }

            $unit = $slot->assignedBloodUnit()->lockForUpdate()->first();

            // unlinkSlot() pairs the slot move with the unit's destination being
            // cleared; with nothing linked there is no destination to clear, so
            // the slot move stands alone.
            $slot = $unit === null
                ? $this->matcher->revertSlot($slot, null, $reason, $actor, $says)
                : $this->matcher->unlinkSlot($slot, $unit, $reason, $actor, $says);

            $this->requests->recompute($request, $actor);

            return $slot;
        });
    }

    private function assertMayCancel(BloodRequestUnit $slot, BsfStaffAccount $actor): void
    {
        if (! $this->visibility->actsOnRequests($actor)) {
            throw new AuthorizationException(
                'Only active staff of an active verified facility can cancel a request slot.'
            );
        }

        // R5.2: a request on behalf of an unverified facility's patient is exclusive to the donation or earmark that
        // made it; its slots end there (the donation's cancellation or redirection, the unit's release), not here.
        if ($slot->request?->from_unverified_bsf_id !== null) {
            throw new AuthorizationException(
                'A paper request is ended from the donation or the unit it was made for.'
            );
        }

        // A slot is the requesting facility's to close. The facility sending a unit for it takes the unit back with Release from
        // request, which reopens the slot instead.
        if ((int) $slot->request?->from_verified_bsf_id !== (int) $actor->bsf_verified_id) {
            throw new AuthorizationException(
                'Only the requesting facility can cancel one of its request slots.'
            );
        }

        if ($actor->role !== BsfStaffRole::Administrator->value) {
            throw new AuthorizationException('Only an administrator can cancel a request slot.');
        }
    }

    private function assertVersion(BloodRequestUnit $slot, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $slot->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }
}
