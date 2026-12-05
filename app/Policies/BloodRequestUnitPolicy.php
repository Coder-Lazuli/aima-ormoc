<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Models\User;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodRequests\SlotUnitRelease;

/**
 * R5.2: the staff decisions a single request slot is subject to.
 *
 * A slot's status is never a staff pick — staff record the underlying decision
 * and the status follows. So each ability here names a decision, and the gates
 * are exactly the ones v13 states for it, no more.
 *
 * Authority to act on requests at all is delegated to
 * BloodRequestVisibility rather than restated, which is what keeps a slot's
 * buttons and the recording actions from disagreeing.
 *
 * Deliberately separate from BloodRequestPolicy rather than folded into it: the
 * subject of every one of these is the slot, and a Filament row action
 * authorizes against its own record's model.
 */
class BloodRequestUnitPolicy
{
    public function __construct(
        private readonly BloodRequestVisibility $visibility,
        private readonly SlotUnitRelease $release,
    ) {}

    /**
     * R5.2, R4.2.7: Release from request on a slot with a unit linked to it. It is the holder's to take the unit back
     * and the requester's to turn it away (SlotUnitRelease says which), never on a paper request. Whether it can be
     * done now (the slot's status, an administrator for another facility's unit) is not asked here: the item is shown
     * disabled with the reason on hover, from the same function the actions refuse with.
     */
    public function releaseUnit(User $user, BloodRequestUnit $slot): bool
    {
        $staff = $this->staffFor($user, $slot);

        return $staff !== null && $this->release->path($slot, $staff) !== null;
    }

    /**
     * R5.2: closing a slot that is no longer needed.
     *
     * ⚠️ DRAFTED BY AGENT — NOT YET CONFIRMED (owner direction): administrators only, since it closes part of what a patient
     * needs. It is the requesting facility's own request, so a
     * facility sending a unit for the slot cannot cancel it: it takes its unit back with Release from request instead.
     *
     * Not offered on a slot the action would refuse: one already cancelled or issued, with its unit in transit or
     * gone from the system (R5.1), so the button is simply absent.
     */
    public function cancelUnit(User $user, BloodRequestUnit $slot): bool
    {
        $staff = $this->staffFor($user, $slot);

        // R5.2: a paper request's slots end with its donation or its unit, not from the request's page.
        if ($staff === null || $slot->request->from_unverified_bsf_id !== null || $staff->role !== BsfStaffRole::Administrator->value || in_array($slot->status, [
            RequestUnitStatus::Cancelled,
            RequestUnitStatus::Issued,
            RequestUnitStatus::InTransit,
            RequestUnitStatus::TransferredOutOfSys,
        ], true)) {
            return false;
        }

        // The requesting facility's own slot: a sender takes its unit back with Release from request instead.
        return (int) $slot->request->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    /**
     * Active staff with a request to act on, or null. The shared half of all
     * three abilities, so "who may act on requests at all" is asked once.
     */
    private function staffFor(User $user, BloodRequestUnit $slot): ?BsfStaffAccount
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || ! $this->visibility->actsOnRequests($staff)) {
            return null;
        }

        // A slot with no loaded request is an inconsistent record, not a
        // permitted one: without it neither the requester nor the handling
        // facility can be identified, so nothing is authorized against it.
        $slot->loadMissing('request');

        return $slot->request === null ? null : $staff;
    }
}
