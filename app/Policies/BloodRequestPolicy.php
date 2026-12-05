<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Models\BloodRequest;
use App\Models\User;
use App\Services\BloodRequests\BloodRequestVisibility;
use Filament\Facades\Filament;

/**
 * R5.1's staff surface, and R7.4's facility tier for the same rows.
 *
 * Read access is delegated to BloodRequestVisibility rather than restated, so
 * this policy and the donation-attempt target picker cannot disagree about who
 * may see a request. That matters because the target picker is the only other
 * place the rule is applied today, and R7.4's published-request tier will be a
 * third.
 *
 * Note the deliberate split between view and publish. A published request is
 * readable network-wide, but that does not make it editable by any facility:
 * only the administering facility owns the changes to it.
 */
class BloodRequestPolicy
{
    public function __construct(
        private readonly BloodRequestVisibility $visibility,
    ) {}

    public function viewAny(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || ! $this->visibility->actsOnRequests($staff)) {
            return false;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id;
    }

    /**
     * R5.1: recording a request is an ordinary operational act, so no role
     * gate. A plain STAFF account at an active facility is as entitled as an
     * ADMINISTRATOR, the same posture R4.2.9 takes for inventory intake.
     */
    public function create(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null && $this->visibility->actsOnRequests($staff);
    }

    public function view(User $user, BloodRequest $request): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null && $this->visibility->mayView($request, $staff);
    }

    /**
     * No blood_requests field is ever staff-edited in place. status is derived
     * from the slots, published_at is set once by its own action, and
     * is_emergency has its own action precisely so that toggling it is an
     * auditable event rather than a form save.
     */
    public function update(User $user, BloodRequest $request): bool
    {
        return false;
    }

    public function delete(User $user, BloodRequest $request): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * R2.7, R5.1: editing the request's physician, patient, blood type and emergency flag (EditBloodRequestAction). Kept separate from
     * update() for the same reason publish() is: the page authorizes precisely this operation and nothing else. Who may; what the
     * request's state allows is RequestActionReasons, shown on the field. RA 10173 Sec. 16(d) correction has no account to go through and
     * no time limit, which is why neither status, publication nor the unverified-facility mode gates the editing of a name; the action
     * refuses the emergency flag and the blood type of a paper request itself.
     */
    public function edit(User $user, BloodRequest $request): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null
            && $this->visibility->actsOnRequests($staff)
            && $this->visibility->isOwnFacility($request, $staff);
    }

    /**
     * Kept separate from update() so the view page can authorize precisely this
     * one-way action and nothing else. Who may, and never a paper request: whether the request is still pending is
     * RequestActionReasons::publish(), shown on the button (B92), and PublishBloodRequestAction refuses it too.
     */
    public function publish(User $user, BloodRequest $request): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null
            && $this->visibility->actsOnRequests($staff)
            && $this->visibility->isOwnFacility($request, $staff)
            && $request->from_unverified_bsf_id === null;
    }

    /**
     * R5.1: an administrator of the requesting facility cancels the request, which cancels every slot that can still be
     * cancelled. Who may; the button is disabled, with the reason, once nothing is left to cancel (all slots cancelled,
     * or only issued or handed-over ones remain): RequestActionReasons::cancel(), B92.
     */
    public function cancel(User $user, BloodRequest $request): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null
            && $this->visibility->actsOnRequests($staff)
            && $this->visibility->isOwnFacility($request, $staff)
            && $staff->role === BsfStaffRole::Administrator->value
            // R5.2: a paper request is filled and ended from its donation or its unit, never from its own page.
            && $request->from_unverified_bsf_id === null;
    }
}
