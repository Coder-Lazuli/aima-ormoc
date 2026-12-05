<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodRequestStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use Illuminate\Support\Collection;

/**
 * R5.1: blood_requests.status is derived from the aggregate state of its
 * blood_request_units and is never directly staff-set.
 *
 * R4.2 depends on this: every R4.2 transition that moves a slot also moves the
 * request's own status, in the same transaction. A unit failing screening, a
 * failed crossmatch, or a unit returned unopened are all invisible at the
 * request level without it.
 */
class BloodRequestStatusRecomputer
{
    /**
     * @param  BsfStaffAccount|null  $actor  null for a system-triggered recompute; leaves updated_by/updated_at untouched
     */
    public function recompute(BloodRequest $request, ?BsfStaffAccount $actor = null): BloodRequest
    {
        $status = $this->derive($request);

        if ($request->status === $status) {
            return $request;
        }

        $write = [
            'status' => $status,
            'version' => $request->version + 1,
        ];

        if ($actor !== null) {
            $write['updated_by'] = $actor->getKey();
            $write['updated_at'] = now();
        }

        $request->update($write);

        return $request;
    }

    private function derive(BloodRequest $request): BloodRequestStatus
    {
        $slots = $request->units()->get();

        if ($slots->isEmpty()) {
            return BloodRequestStatus::Pending;
        }

        // R5.2: an unverified-facility request is resolved by handing the unit
        // off the system, never by issuing it, so its terminal slot status is
        // TRANSFERRED_OUT_OF_SYS. Slots nothing can ever fill are CANCELLED
        // rather than left PENDING, and are excluded from the aggregate.
        if ($request->from_unverified_bsf_id !== null) {
            return $this->deriveUnverified($slots);
        }

        // R5.1-EX4: PENDING persists while any slot still has no unit assigned.
        if ($slots->contains(fn (BloodRequestUnit $slot): bool => $slot->status->isOpenForMatch())) {
            return BloodRequestStatus::Pending;
        }

        // A cancelled slot is no longer needed, so it takes no part in what the others add up to (as deriveUnverified()
        // does too): two slots on site and a third cancelled is a request with its units on site, not a pending one.
        $active = $slots->reject(
            fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Cancelled,
        );

        // R5.1: every slot cancelled.
        if ($active->isEmpty()) {
            return BloodRequestStatus::Cancelled;
        }

        if ($active->every(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Issued)) {
            // R5.1: "all remaining (not-yet-issued) slots are cancelled; already-issued slots are unaffected": a request
            // that gave a unit out and had the rest cancelled reads CANCELLED, which decisions.md ("already-issued slots
            // survive a cancellation") says is what the state means. Otherwise every slot was issued.
            return $slots->count() > $active->count() ? BloodRequestStatus::Cancelled : BloodRequestStatus::Done;
        }

        // Every remaining slot has its unit, here or on its way. Only once all of them have arrived is it on site; until
        // then the units are assigned, which needs nothing from the network or from donors.
        if ($active->every(fn (BloodRequestUnit $slot): bool => $slot->status->isOnSiteOrLater())) {
            return BloodRequestStatus::UnitsOnSite;
        }

        return BloodRequestStatus::UnitsAssigned;
    }

    /**
     * @param  Collection<int, BloodRequestUnit>  $slots
     */
    private function deriveUnverified(Collection $slots): BloodRequestStatus
    {
        $active = $slots->reject(
            fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Cancelled,
        );

        if ($active->isEmpty()) {
            return BloodRequestStatus::Cancelled;
        }

        if ($active->every(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::TransferredOutOfSys)) {
            return BloodRequestStatus::Done;
        }

        if ($active->every(fn (BloodRequestUnit $slot): bool => $slot->status->isOnSiteOrLater())) {
            return BloodRequestStatus::UnitsOnSite;
        }

        // A slot with nothing linked yet is still waiting; one with a unit on its way is assigned.
        return $active->contains(fn (BloodRequestUnit $slot): bool => $slot->status->isOpenForMatch())
            ? BloodRequestStatus::Pending
            : BloodRequestStatus::UnitsAssigned;
    }
}
