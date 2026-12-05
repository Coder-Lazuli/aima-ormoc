<?php

namespace App\Actions;

use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.7, R5.2: the facility that holds a unit takes it back from the request slot it is linked to, whichever
 * facility made the request, saying why.
 *
 * It does what a decline or a failed crossmatch does and no more: the unit is unlinked and is ordinary stock
 * again, any destination set for that request is cleared, and the slot returns to pending so the request stays open
 * for another unit. The facility it was set aside for is told by the unlink itself (unless it is the one releasing).
 * Only while the unit is still where the slot can give it up: not once it is in transit, issued or out of the
 * system. A unit for an unverified facility's request can be released too; that request is exclusive to the one
 * donation or earmark that made it, so its slot is cancelled instead of reopened (R5.2), and the unit's destination,
 * which is the unverified facility, is cleared here since nobody else will.
 */
class ReleaseLinkedUnitAction
{
    /** The slot statuses a unit can be released from. */
    private const RELEASABLE = [
        RequestUnitStatus::ScreeningUnit,
        RequestUnitStatus::ReadyForPickup,
        RequestUnitStatus::OnSite,
    ];

    /** What the release modal says, on the unit's page and on the request's slot menu alike. */
    public static function modalDescription(bool $paperRequest): string
    {
        return $paperRequest
            ? 'This unit was set aside for an unverified facility\'s request, which no other unit can fill, so the request slot is cancelled. This unit becomes ordinary stock again.'
            : 'The request slot goes back to pending and stays open for another unit. This unit becomes ordinary stock again, and the requesting facility, if it is another one, is told why.';
    }

    public function __construct(
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestStatusRecomputer $requests,
    ) {}

    /** Why this unit cannot be released from its request, or null when it can. */
    public static function whyNot(BloodUnit $unit): ?string
    {
        $slot = $unit->request_unit_id === null ? null : $unit->requestUnit;

        if ($slot === null) {
            return 'This unit is not linked to a blood request.';
        }

        if (! in_array($slot->status, self::RELEASABLE, true)) {
            return sprintf('A unit whose request slot is %s can no longer be released from it.', mb_strtolower($slot->status->getLabel()));
        }

        return null;
    }

    public function handle(BloodUnit $unit, string $reason, BsfStaffAccount $actor, ?int $baseVersion = null, bool $notify = true): BloodUnit
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'reason' => $reason === '' ? 'Say why the unit is being released.' : 'The reason may not be longer than 2000 characters.',
            ]);
        }

        return DB::transaction(function () use ($unit, $reason, $actor, $baseVersion, $notify): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($baseVersion !== null && (int) $baseVersion !== (int) $unit->version) {
                throw ValidationException::withMessages([
                    'version' => 'This record was modified by another user. Please refresh and try again.',
                ]);
            }

            $this->custody->assertHeldBy($unit, $actor);

            if (($why = self::whyNot($unit)) !== null) {
                throw ValidationException::withMessages(['request_unit_id' => $why]);
            }

            $slot = $unit->requestUnit()->lockForUpdate()->firstOrFail();
            $request = $slot->request()->firstOrFail();

            $this->matcher->unlinkSlot($slot, $unit, RequestUnitAction::UnitRejected, $actor, $reason, notify: $notify);

            // The unlink also ends the reservation made for the request (a paper request's unverified facility included) and
            // takes the unit out of the batch it was in (R4.2.10).
            $this->requests->recompute($request, $actor);

            return $unit->refresh();
        }, 3);
    }
}
