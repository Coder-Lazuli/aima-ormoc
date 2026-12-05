<?php

namespace App\Services\Donations;

use App\Actions\RecordRequestUnitProgressAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BatchPlacement;
use App\Services\BloodUnits\BloodUnitCrossmatch;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.1 + R4.2.2 + R5.2 - the slot-matching engine.
 *
 * v10 replaced v9's "bind the attempt to one slot at intake" model with: an
 * attempt is bound to a request as a whole, and slots are matched to units
 * only once a unit physically exists. A slot is never held by a mid-donation
 * status - it stays PENDING until a unit is linked, then moves straight to
 * SCREENING_UNIT.
 *
 * Every method expects to run inside a caller-managed transaction so the slot
 * link, its timeline row and the unit write commit together.
 */
class BloodRequestSlotMatcher
{
    public const WHOLE_BLOOD = 'WHOLE_BLOOD';

    public function __construct(
        private readonly RecordRequestUnitProgressAction $progress,
        private readonly BloodUnitCrossmatch $crossmatch,
        private readonly IncomingReservationNotifier $notifier,
    ) {}

    /**
     * R4.2.1: the collection-decision view of what the linked request still
     * needs, computed the same way as R7.4's aggregate progress figures but
     * scoped per component.
     *
     * Grouped in one query rather than a count per component, so the
     * per-component breakdown R4.2.1 asks for costs no extra round trip over
     * the single total it replaced.
     */
    public function collectionOptions(BloodRequest $request): CollectionOptions
    {
        $byComponent = $request->units()->open()
            ->selectRaw('component, count(*) as slots')
            ->groupBy('component')
            ->pluck('slots', 'component')
            ->map(fn (int|string $slots): int => (int) $slots)
            ->all();

        $openTotal = array_sum($byComponent);
        $openWholeBlood = $byComponent[self::WHOLE_BLOOD] ?? 0;

        return new CollectionOptions(
            hasOpenSlots: $openTotal > 0,
            openSlots: $openTotal,
            openWholeBloodSlots: $openWholeBlood,
            openComponentSlots: $openTotal - $openWholeBlood,
            openSlotsByComponent: $byComponent,
        );
    }

    /**
     * R4.2.1: QUARANTINED is only ever offered when an open WHOLE_BLOOD slot
     * exists, so the immediate match is guaranteed and there is no leftover
     * case at this step. Any other path must be refused here rather than
     * silently linking nothing.
     */
    public function linkWholeBloodAtCollection(
        BloodRequest $request,
        BloodUnit $unit,
        BsfVerified $collectingBank,
        BsfStaffAccount $actor,
    ): BloodRequestUnit {
        $slot = $this->lockFirstOpenSlot($request, $unit, self::WHOLE_BLOOD);

        if ($slot === null) {
            throw ValidationException::withMessages([
                'collection_path' => 'A quarantine collection requires an open whole-blood slot on the linked request.',
            ]);
        }

        return $this->linkUnit($slot, $unit, $collectingBank, $actor, batchId: $this->batchForAutoLink($request, $collectingBank, $actor, 'for request %s when its donation was collected'));
    }

    /**
     * R4.2.10: a unit the system links to a request of another facility (or a paper request) goes into the sender's batch
     * for that request, new or already open; one linked to the sender's own request needs none. Null for no batch.
     */
    private function batchForAutoLink(BloodRequest $request, BsfVerified $sender, BsfStaffAccount $actor, string $because): ?string
    {
        return app(BatchPlacement::class)
            ->forRequest($sender, $actor, $request, sprintf($because, $request->reference()))
            ?->getKey();
    }

    /**
     * R4.2.2: auto-matching runs once, at the moment processing completes. For
     * each newly created child, take the first open slot whose component the
     * child exactly satisfies.
     *
     * The request is read from the ROOT unit, not the child: R4.2.2 is explicit
     * that a child does not inherit request_id and only receives it at the
     * moment of this match, so a child that has not been matched yet cannot
     * name its own request.
     *
     * Matching is exact only - never compatibility-aware. The unit's type and
     * Rh are checked against the request's own type/rh inside
     * lockFirstOpenSlot(), because that is where the schema keeps them.
     * Broader clinical judgment (substituting a compatible-but-different type)
     * goes through the manual earmark path.
     */
    public function linkComponentAtProcessing(
        BloodUnit $root,
        BloodUnit $child,
        BsfVerified $collectingBank,
        BsfStaffAccount $actor,
    ): ?BloodRequestUnit {
        if ($root->request_id === null) {
            // A walk-in donation has no request to satisfy; the child is
            // ordinary inventory.
            return null;
        }

        $request = BloodRequest::query()
            ->whereKey($root->request_id)
            ->lockForUpdate()
            ->first();

        if ($request === null) {
            // The originating request vanished between collection and
            // processing; the child simply becomes ordinary inventory.
            return null;
        }

        // R3.1: a suspended facility's request takes nothing new; the child is ordinary inventory.
        $slot = $request->requesterIsActive() ? $this->lockFirstOpenSlot($request, $child, $child->component) : null;

        if ($slot === null) {
            // R4.2.2: an unmatched child stays fully untagged. There is no live
            // decision point here - the donor is long gone - so it settles as
            // ordinary inventory rather than waiting on a staff prompt.
            return null;
        }

        return $this->linkUnit($slot, $child, $collectingBank, $actor, batchId: $this->batchForAutoLink($request, $collectingBank, $actor, 'for request %s when its donation was processed'));
    }

    /**
     * R5.2: staff may manually earmark any existing STORED unit to a slot,
     * independent of how that unit came to exist. The handling facility's
     * linked unit is always their own held unit.
     */
    public function earmarkStoredUnit(
        BloodRequestUnit $slot,
        BloodUnit $unit,
        BsfVerified $handlingBsf,
        BsfStaffAccount $actor,
        ?string $notes = null,
        ?string $batchId = null,
    ): BloodRequestUnit {
        if ($unit->status !== BloodUnitStatus::Stored) {
            throw ValidationException::withMessages([
                'blood_unit_id' => 'Only a stored blood unit can be earmarked to a request slot.',
            ]);
        }

        if ((int) $unit->kept_by_verified_bsf !== (int) $handlingBsf->getKey()) {
            throw ValidationException::withMessages([
                'blood_unit_id' => 'A facility can only link a unit it currently holds.',
            ]);
        }

        if (! $slot->status->isOpenForMatch()) {
            throw ValidationException::withMessages([
                'request_unit_id' => 'The selected request slot is no longer open.',
            ]);
        }

        // R5.2: a unit can hold one slot only. Linking an already-linked unit
        // would orphan the first slot with no unit behind it.
        if ($unit->request_unit_id !== null) {
            throw ValidationException::withMessages([
                'blood_unit_id' => 'This blood unit is already linked to a request slot.',
            ]);
        }

        // R4.2.7: a unit holds one reservation. One already set aside for a facility's stock is cleared first, or the
        // facility would be overwritten and a later decline could not tell which reservation to clear.
        if ($unit->destination_bsf_id !== null) {
            throw ValidationException::withMessages([
                'blood_unit_id' => 'This blood unit is already reserved for a facility. Clear that reservation first.',
            ]);
        }

        $slot = $this->linkUnit($slot, $unit, $handlingBsf, $actor, $notes, $batchId);

        // R5.2: an earmarked unit is already STORED, so its screening is done.
        // The slot lands where the unit physically is instead of waiting in
        // SCREENING_UNIT for a result that will never come.
        if ($slot->status === RequestUnitStatus::ScreeningUnit) {
            return $this->advanceAfterScreening($unit, $actor) ?? $slot;
        }

        return $slot;
    }

    /**
     * The single write path for "a unit is now this slot's unit". Sets both
     * request_id and request_unit_id, moves the slot, fires the matching
     * timeline action, and records the handling facility.
     */
    public function linkUnit(
        BloodRequestUnit $slot,
        BloodUnit $unit,
        BsfVerified $handlingBsf,
        BsfStaffAccount $actor,
        ?string $notes = null,
        ?string $batchId = null,
    ): BloodRequestUnit {
        $this->assertLinkable($slot, $unit);

        $request = $this->requestFor($slot);

        // R3.1: nothing new is linked to a suspended facility, so neither are its requests.
        if (! $request->requesterIsActive()) {
            throw ValidationException::withMessages([
                'request_unit_id' => 'The facility that asked for this blood is suspended, so no unit can be linked to its request now.',
            ]);
        }

        // R4.2.10: a unit linked to another facility's request (or an unverified facility's paper request) is set aside for
        // that facility, so it is on its way to it: it goes in a batch for the request, which is how the facility sees it as
        // incoming and the sender hands it to a courier (a paper request's unit leaves the network with it). A unit linked
        // to the holder's own request needs none. The link is the one step every path shares, so the batch is made here
        // when the caller has not already put the unit in one.
        $batchId ??= $this->batchForAutoLink($request, $handlingBsf, $actor, 'for request %s when a unit was linked');

        $this->recordUnitReservation($slot, $unit, $actor, $notes, $batchId);

        // R4.2.5: linking to a request whose patient this unit has already passed means the
        // unit was screened and crossmatched for that patient before, so the
        // slot does not go back to SCREENING_UNIT - it lands where the unit
        // physically is, via the same R5.2 derivation used after a pass. The
        // transit sequence is untouched: a unit held elsewhere still has to
        // progress READY_FOR_PICKUP -> IN_TRANSIT -> ON_SITE.
        if ($this->crossmatch->hasPassed($unit, $slot->blood_request_id)) {
            return $this->progressPreviouslyCrossmatchedSlot($slot, $unit, $request, $actor, $handlingBsf);
        }

        return $this->markSlotForScreening($slot, $unit, $actor, $handlingBsf);
    }

    private function recordUnitReservation(
        BloodRequestUnit $slot,
        BloodUnit $unit,
        BsfStaffAccount $actor,
        ?string $notes = null,
        ?string $batchId = null,
    ): void {
        $unit->update([
            'request_id' => $slot->blood_request_id,
            'request_unit_id' => $slot->getKey(),
            // R4.2.10: the batch the unit joins as it is linked to the request.
            ...($batchId === null ? [] : ['batch_id' => $batchId]),
            'updated_at' => now(),
            'updated_by' => $actor->getKey(),
            'version' => $unit->version + 1,
        ]);

        $unit->timeline()->create([
            'action' => BloodUnitAction::Reserved,
            'recorded_by' => $actor->getKey(),
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => sprintf('Reserved for request unit %s.', $slot->getKey()),
            'notes' => $notes,
            'occured_at' => now(),
            'request_id' => $slot->blood_request_id,
            'request_unit_id' => $slot->getKey(),
            'batch_id' => $batchId,
        ]);
    }

    private function progressPreviouslyCrossmatchedSlot(
        BloodRequestUnit $slot,
        BloodUnit $unit,
        BloodRequest $request,
        BsfStaffAccount $actor,
        BsfVerified $handlingBsf,
    ): BloodRequestUnit {
        $isOnSite = (int) $unit->kept_by_verified_bsf === (int) $request->from_verified_bsf_id;

        return $this->progress->handle(
            $slot,
            $isOnSite ? RequestUnitAction::MarkedOnSite : RequestUnitAction::MarkedReadyForPickup,
            $actor,
            $handlingBsf,
        );
    }

    private function markSlotForScreening(
        BloodRequestUnit $slot,
        BloodUnit $unit,
        BsfStaffAccount $actor,
        BsfVerified $handlingBsf,
    ): BloodRequestUnit {
        $slot->update([
            'status' => RequestUnitStatus::ScreeningUnit,
            'handling_bsf_verified_id' => $handlingBsf->getKey(),
            'updated_at' => now(),
            'version' => $slot->version + 1,
        ]);

        $slot->timeline()->create([
            'action' => RequestUnitAction::ScreeningUnit,
            'recorded_by' => $actor->getKey(),
            'description' => sprintf(
                'Unit %s linked for screening by %s.',
                $unit->getKey(),
                $handlingBsf->display_name,
            ),
            'occured_at' => now(),
        ]);

        return $slot->refresh();
    }

    /**
     * R4.2.5 re-link block: a unit that has FAILED crossmatching with a
     * patient can never be linked to any request of that patient again.
     *
     * Scoped to the patient, never global - a unit rejected for one patient may
     * still be linked and crossmatched for another.
     *
     * Note this is a LINK-time check only. App. A records that crossmatch
     * result rows have no void/correction path, so a mistaken result cannot be
     * undone - the block it creates is permanent for that pairing.
     */
    private function assertLinkable(BloodRequestUnit $slot, BloodUnit $unit): void
    {
        if ($this->crossmatch->hasFailed($unit, $slot->blood_request_id)) {
            throw ValidationException::withMessages([
                'request_unit_id' => 'This unit failed crossmatching with this request\'s patient and cannot be linked to any of their requests again.',
            ]);
        }

        // R5.2: whatever the caller, a unit is linked only to a request of exactly its blood type and Rh. The pickers keep
        // other units off the list; this is the check behind them.
        if (! $this->matchesRequestType($this->requestFor($slot), $unit)) {
            throw ValidationException::withMessages([
                'blood_unit_id' => 'This unit\'s blood type is not the request\'s.',
            ]);
        }

        // R5.2: and only to a request unit asking for its component.
        if ((string) $unit->component !== (string) $slot->component) {
            throw ValidationException::withMessages([
                'blood_unit_id' => 'This unit is not the component this request unit asks for.',
            ]);
        }
    }

    /**
     * R4.2.1/R5.2: once the shared donation screening result passes, a linked
     * unit advances the slot to ON_SITE when it is STORED at the requesting
     * facility, or to READY_FOR_PICKUP when it sits anywhere else. This is the
     * one derivation rule R4.2.1 defers to R5.2 for.
     *
     * A unit with no slot linked yet returns null - there is nothing to advance.
     *
     * R7.5-05: `$occuredAt` is the screening event's real time, forwarded so the
     * derived slot row sorts where the event happened rather than where it was
     * typed.
     */
    public function advanceAfterScreening(
        BloodUnit $unit,
        BsfStaffAccount $actor,
        ?Carbon $occuredAt = null,
    ): ?BloodRequestUnit {
        $slot = $this->lockLinkedSlot($unit);

        if ($slot === null) {
            return null;
        }

        $request = $slot->request;

        // R5.2: an unverified-facility request's unit is always awaiting
        // dispatch to the unverified facility, even while the administering
        // facility physically holds it - so READY_FOR_PICKUP, never ON_SITE.
        $isOnSite = $request->from_unverified_bsf_id === null
            && (int) $unit->kept_by_verified_bsf === (int) $request->from_verified_bsf_id;

        // R5.2 keeps one writer for a slot's status: the action, which
        // re-locks and appends the timeline row in the caller's transaction.
        return $this->progress->handle(
            $slot,
            $isOnSite ? RequestUnitAction::MarkedOnSite : RequestUnitAction::MarkedReadyForPickup,
            $actor,
            occuredAt: $occuredAt,
        );
    }

    /**
     * R4.2.7/R5.2: the slot's own move when a linked unit is handed to a
     * courier.
     *
     * SENT_FOR_TRANSIT is one shared action whose resulting status diverges by
     * mode, and the divergence is carried by the resulting status rather than a
     * second action: IN_TRANSIT for a standard request, and straight to
     * TRANSFERRED_OUT_OF_SYS for an unverified-facility one, which is terminal
     * for that slot because the unit never arrives on-system (R5.2). The
     * unverified unit is also never ON_SITE or ISSUED for that reason.
     *
     * Lives here rather than in the transfer action because the slot's status is
     * derived from the unit's, and the matcher is where every other such
     * derivation already sits.
     *
     * A unit with no slot linked returns null - a plain cross-facility transfer
     * to general inventory has no slot to advance.
     */
    public function advanceAfterDispatch(BloodUnit $unit, BsfStaffAccount $actor): ?BloodRequestUnit
    {
        $slot = $this->lockLinkedSlot($unit);

        if ($slot === null) {
            return null;
        }

        $request = $this->requestFor($slot);

        return $this->progress->handle(
            $slot,
            RequestUnitAction::SentForTransit,
            $actor,
            statusOverride: $request->from_unverified_bsf_id !== null
                ? RequestUnitStatus::TransferredOutOfSys
                : null,
        );
    }

    /**
     * R5.2: detach a unit from a slot, whatever the reason. The one place the
     * unlink happens, so the two halves cannot drift apart.
     *
     * v13's unlink mechanics for FAILED_CROSSMATCHING (R4.2.5) and
     * REQUESTER_DECLINED (R5.2) are word-for-word the same, and R4.2.1 says the
     * screening reversion uses "the same mechanism as a failed crossmatch's" -
     * so all three arrive here rather than each restating it.
     */
    public function unlinkSlot(
        BloodRequestUnit $slot,
        BloodUnit $unit,
        RequestUnitAction $action,
        ?BsfStaffAccount $actor,
        string $reason,
        ?string $notes = null,
        ?Carbon $occuredAt = null,
        bool $notify = true,
    ): BloodRequestUnit {
        $this->clearReservationHeldForThisRequest(
            $unit,
            $this->requestFor($slot),
            $actor,
            $slot->getKey(),
            $reason,
            $occuredAt,
            $notify,
        );

        return $this->revertSlot($slot, $unit, $action, $actor, $reason, $notes, $occuredAt);
    }

    /**
     * R4.2.7/R4.2.5: a destination reservation is cleared only when it was set
     * for THIS request. A unit separately destined for another facility's
     * general inventory keeps that reservation, since nothing about this slot
     * says anything about it.
     *
     * Public rather than private because it stands on its own: R4.2.5 allows
     * crossmatching a unit that is not linked to a slot at all ("crossmatching
     * may occur before or after a unit is linked to a slot"), and v13 still
     * clears a reservation that was made for that request. So the reservation
     * half must be reachable without a slot to hand.
     *
     * `destination_bsf_id` points at blood_service_facilities while
     * `blood_requests.from_verified_bsf_id` points at bsf_verified, so the
     * comparison goes through the verified row's bsf_id.
     */
    public function clearReservationHeldForThisRequest(
        BloodUnit $unit,
        BloodRequest $request,
        ?BsfStaffAccount $actor,
        ?int $slotId = null,
        string $reason = 'The reservation was released.',
        ?Carbon $occuredAt = null,
        bool $notify = true,
    ): void {
        // A paper request is for an unverified facility: its `from_verified_bsf_id` is only the bank that made it, which the
        // unit was never set aside for. Nobody here is told when that reservation ends (R4.2.7).
        $paper = $request->from_unverified_bsf_id !== null;
        $requestingFacility = $paper ? null : $request->fromBsfVerified;
        $reservedFor = $paper ? $request->fromBsfUnverified?->bsf_id : $requestingFacility?->bsf_id;

        if (
            $unit->destination_bsf_id === null
            || $reservedFor === null
            || (int) $unit->destination_bsf_id !== (int) $reservedFor
        ) {
            return;
        }

        // R4.2.10: a unit that comes off its request leaves its batch with the reservation, and the batch ends when
        // none is left.
        $batchId = $unit->batch_id;

        $unit->update([
            ...($batchId === null ? [] : ['batch_id' => null]),
            ...($actor === null ? [] : ['updated_by' => $actor->getKey()]),
            'updated_at' => now(),
            'version' => $unit->version + 1,
        ]);

        // Written directly rather than through the lifecycle service, exactly as
        // linkUnit() writes its own RESERVED row: the status is unchanged here
        // (the unit stays STORED), so there is no transition to derive.
        $unit->timeline()->create([
            'action' => BloodUnitAction::ReservationCleared,
            'recorded_by' => $actor?->getKey(),
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => 'Reservation cleared when the request slot was released.',
            // R7.5-05: it belongs to the moment of the event that released the slot.
            'occured_at' => $occuredAt ?? now(),
            'request_id' => $request->getKey(),
            'request_unit_id' => $slotId,
            'batch_id' => $batchId,
        ]);

        if ($batchId !== null) {
            app(BatchMembership::class)->unitLeft($batchId, $actor);
        }

        // R4.2.7: the requesting facility was told a unit was coming; it is told when that ends from the other side.
        if ($notify && $requestingFacility !== null) {
            $this->notifier->notifyWithdrawn($unit, $requestingFacility, $reason, $actor);
        }
    }

    /**
     * R4.2.1/R4.2.4/R4.2.5: unlink a unit from a request slot and return the slot
     * to PENDING. The FAILED_SCREENING revert, the FAILED_CROSSMATCHING revert
     * and R5.2's decline/cancellation all go through unlinkSlot() above, which
     * pairs this with the reservation clearing.
     *
     * R5.2: on an unverified-facility request the same triggers CANCEL the slot
     * instead of reopening it - the request is exclusive to the one donation
     * that created it, so a PENDING slot there could never be refilled.
     *
     * `$unit` is nullable because a slot can be closed with nothing linked to
     * it: cancelling an open PENDING slot is the commonest case there is, and
     * there is no unit whose destination needs clearing.
     *
     * R7.5-05: `$occuredAt` is the real time of the event this row is derived
     * from, for the callers whose event can be backdated. Left null by the live
     * staff decisions (decline, cancellation), which happened just now.
     */
    public function revertSlot(
        BloodRequestUnit $slot,
        ?BloodUnit $unit,
        RequestUnitAction $action,
        ?BsfStaffAccount $actor,
        string $reason,
        ?string $notes = null,
        ?Carbon $occuredAt = null,
    ): BloodRequestUnit {
        if ($unit !== null) {
            $unit->update([
                'request_id' => null,
                'request_unit_id' => null,
                'updated_at' => now(),
                ...($actor === null ? [] : ['updated_by' => $actor->getKey()]),
                'version' => $unit->version + 1,
            ]);
        }

        $request = $this->requestFor($slot);

        $isUnverified = $request->from_unverified_bsf_id !== null;

        $slot->update([
            'status' => $isUnverified
                ? RequestUnitStatus::Cancelled
                : RequestUnitStatus::forAction($action),
            // The handling facility is the one holding the slot's unit, so a slot that has let it go has none.
            'handling_bsf_verified_id' => null,
            'updated_at' => now(),
            'version' => $slot->version + 1,
        ]);

        $slot->timeline()->create([
            'action' => $action,
            'recorded_by' => $actor?->getKey(),
            'description' => $reason,
            // R5.2: request_unit_timeline.notes is required when the action is
            // REQUESTER_DECLINED. The column already exists and nothing wrote
            // it, so the one staff decision v13 says must carry a reason was
            // the one decision that could not.
            'notes' => $notes,
            'occured_at' => $occuredAt ?? now(),
        ]);

        return $slot->refresh();
    }

    private function lockLinkedSlot(BloodUnit $unit): ?BloodRequestUnit
    {
        if ($unit->request_unit_id === null) {
            return null;
        }

        return BloodRequestUnit::query()
            ->whereKey($unit->request_unit_id)
            ->lockForUpdate()
            ->first();
    }

    private function requestFor(BloodRequestUnit $slot): BloodRequest
    {
        return $slot->relationLoaded('request')
            ? $slot->getRelation('request')
            : $slot->request()->firstOrFail();
    }

    /**
     * R4.2.2/R5.2: the first open slot a unit exactly satisfies.
     *
     * v13 requires exact matching on (type, rh_factor, component) and never
     * compatibility-aware matching. The schema expresses that without a
     * per-slot type column: `blood_request_units` carries only `component`,
     * and its parent `blood_requests` row carries the single `blood_type`/
     * `rh_factor` the request is for. A slot therefore inherits its request's
     * type, so checking the unit's type/rh against the REQUEST is the same
     * exactness the requirement asks for, resolved along the relationship the
     * schema already has.
     *
     * That parent check matters most on the `PROCESSING` path: the root was
     * type-matched to the request when the attempt was targeted, but a
     * component's own row is what gets linked here, and this is the last point
     * at which a mismatched unit can be kept out of a patient's slot.
     */
    private function lockFirstOpenSlot(BloodRequest $request, ?BloodUnit $unit, ?string $component = null): ?BloodRequestUnit
    {
        if (! $this->matchesRequestType($request, $unit)) {
            return null;
        }

        return BloodRequestUnit::query()
            ->where('blood_request_id', $request->getKey())
            ->where('status', RequestUnitStatus::Pending)
            ->when($component !== null, fn (Builder $query) => $query->where('component', $component))
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Exact type/rh agreement between a unit and the request its slot belongs
     * to. A unit with no type check to make (a null unit) is not filtered out -
     * the caller's own guards decide that case.
     */
    private function matchesRequestType(BloodRequest $request, ?BloodUnit $unit): bool
    {
        if ($unit === null) {
            return true;
        }

        return (string) $unit->type === (string) $request->blood_type
            && (string) $unit->rh_factor === (string) $request->rh_factor;
    }
}
