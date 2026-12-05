<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\IncomingReservationNotifier;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R5.2: the requesting facility declines a unit offered to one of its slots.
 *
 * Kept distinct from UNIT_REJECTED, and the distinction is the whole point of
 * the action: the unit failed no test, it simply is not what this slot needs
 * right now. So the slot reopens rather than closing — the patient still needs
 * it and another unit can be matched in. That is why the derived status is
 * PENDING and not CANCELLED.
 *
 * Every gate here is stated by v13 and none is added: the slot must be
 * SCREENING_UNIT or READY_FOR_PICKUP, the actor must be staff of the requesting
 * facility (an administrator when the unit comes from another facility), and a
 * reason is mandatory.
 *
 * An unverified-facility request is refused: its slots are exclusive to the
 * one donation or earmark that created it, and where a standard slot would
 * reopen they are cancelled instead (R5.2), so a decline has no meaning there.
 */
class DeclineRequestUnitAction
{
    public function __construct(
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly IncomingReservationNotifier $notifier,
    ) {}

    /** The slot statuses a unit can be declined from. */
    private const DECLINABLE = [
        RequestUnitStatus::ScreeningUnit,
        RequestUnitStatus::ReadyForPickup,
    ];

    /** Why this person cannot decline this slot's unit, or null when they can: the page's disabled reason and the refusals below. */
    public static function whyNot(BloodRequestUnit $slot, BsfStaffAccount $actor): ?string
    {
        return self::statusRefusal($slot) ?? self::roleRefusal($slot->assignedBloodUnit, $actor);
    }

    private static function statusRefusal(BloodRequestUnit $slot): ?string
    {
        return in_array($slot->status, self::DECLINABLE, true)
            ? null
            : sprintf(
                'A unit can only be declined while the slot is awaiting screening or ready for pickup; this one is %s.',
                $slot->status->getLabel(),
            );
    }

    /** A unit that comes from another facility is turned away by an administrator, as Reject incoming is; one this facility holds itself, by any staff. */
    private static function roleRefusal(?BloodUnit $unit, BsfStaffAccount $actor): ?string
    {
        return $unit !== null
            && (int) $unit->kept_by_verified_bsf !== (int) $actor->bsf_verified_id
            && $actor->role !== BsfStaffRole::Administrator->value
                ? 'Only an administrator can decline a unit that comes from another facility.'
                : null;
    }

    public function handle(
        BloodRequestUnit $slot,
        string $reason,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        bool $notify = true,
    ): BloodRequestUnit {
        $validated = Validator::make(['reason' => $reason], [
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        if (trim($validated['reason']) === '') {
            throw ValidationException::withMessages([
                'reason' => 'A decline must say why this unit was not wanted.',
            ]);
        }

        return DB::transaction(function () use ($slot, $validated, $actor, $baseVersion, $notify): BloodRequestUnit {
            $slot = BloodRequestUnit::query()
                ->whereKey($slot->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($slot, $baseVersion);

            $request = $slot->request()->firstOrFail();

            $this->assertMayDecline($request, $actor);

            if (($why = self::statusRefusal($slot)) !== null) {
                throw ValidationException::withMessages(['request_unit_id' => $why]);
            }

            $unit = $slot->assignedBloodUnit()->lockForUpdate()->first();

            // SCREENING_UNIT and READY_FOR_PICKUP are only ever derived from a
            // linked unit, so an unlinked slot in either means the record is
            // inconsistent.
            // Refusing says so; carrying on would fabricate a unit to unlink.
            if ($unit === null) {
                throw ValidationException::withMessages([
                    'request_unit_id' => 'This slot is ready for pickup but no blood unit is linked to it.',
                ]);
            }

            if (($why = self::roleRefusal($unit, $actor)) !== null) {
                throw new AuthorizationException($why);
            }

            $slot = $this->matcher->unlinkSlot(
                $slot,
                $unit,
                RequestUnitAction::RequesterDeclined,
                $actor,
                $validated['reason'],
                $validated['reason'],
            );

            // R4.2.7: the facility holding the unit is told it was declined, and why (nothing is sent when the
            // requesting facility holds it itself). A batch's turn-down tells it once for the whole action (R4.2.10), so
            // it asks for none here.
            if ($notify) {
                $actor->loadMissing('bsfVerified');
                $this->notifier->notifyRejected($unit, $actor->bsfVerified, $validated['reason']);
            }

            // R5.2: the request's own status recomputes as usual.
            $this->requests->recompute($request, $actor);

            return $slot;
        }, 3);
    }

    private function assertMayDecline(BloodRequest $request, BsfStaffAccount $actor): void
    {
        if (! $this->visibility->actsOnRequests($actor)) {
            throw new AuthorizationException(
                'Only active staff of an active verified facility can decline a blood unit.'
            );
        }

        if ($request->from_unverified_bsf_id !== null) {
            throw new AuthorizationException(
                'A request on behalf of an unverified facility\'s patient cannot be declined; its slots close instead.'
            );
        }

        if (! $this->visibility->isOwnFacility($request, $actor)) {
            throw new AuthorizationException(
                'Only staff of the requesting facility can decline a unit against one of its slots.'
            );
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
