<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\BsfStaffAccount;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use Filament\Facades\Filament;

/**
 * R3.3 facility side. Every ability requires the actor to be a non-suspended
 * ADMINISTRATOR of the same facility as the target account. There is no
 * delete — R3.3 suspends, it does not delete.
 *
 * An active app administrator may also manage any facility's staff (R1.18), with
 * the same guard: not their own account. A facility may be left without an
 * administrator; the screen warns and an app admin can add one again.
 *
 * Named BsfStaffAccountPolicy (not the plan's FacilityStaffAccountPolicy) so
 * Gate's auto-discovery resolves it for the BsfStaffAccount model.
 */
class BsfStaffAccountPolicy
{
    private function actingFacilityAdministrator(User $user): ?BsfStaffAccount
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || $staff->suspended || $staff->role !== BsfStaffRole::Administrator->value) {
            return null;
        }

        if ($staff->bsfVerified?->status !== BsfStatus::Active) {
            return null;
        }

        return $staff;
    }

    public function viewAny(User $user): bool
    {
        $staff = $this->actingFacilityAdministrator($user);

        if ($staff === null) {
            return false;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id;
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, BsfStaffAccount $account): bool
    {
        if ($account->user?->profile?->block_status === ProfileBlockStatus::Blocked) {
            return false;
        }

        if ($this->isActiveAppAdmin($user)) {
            return true;
        }

        $staff = $this->actingFacilityAdministrator($user);

        return $staff !== null && (int) $staff->bsf_verified_id === (int) $account->bsf_verified_id;
    }

    public function reactivate(User $user, BsfStaffAccount $account): bool
    {
        return $this->update($user, $account);
    }

    public function suspend(User $user, BsfStaffAccount $account): bool
    {
        if (! $this->update($user, $account)) {
            return false;
        }

        if ((int) $account->user_id === (int) $user->id) {
            return false;
        }

        return true;
    }

    /** Nobody changes their own role: a promotion is for someone else to grant, and a demotion to someone else to ask for. */
    public function changeRole(User $user, BsfStaffAccount $account): bool
    {
        return $this->update($user, $account) && (int) $account->user_id !== (int) $user->id;
    }

    /** Moving staff to another facility is for an active app admin only, never on their own account (R1.18). */
    public function changeFacility(User $user, BsfStaffAccount $account): bool
    {
        return $this->isActiveAppAdmin($user) && (int) $account->user_id !== (int) $user->id;
    }

    /** The same answer as everywhere else: an app admin acts as one in the admin panel only. */
    private function isActiveAppAdmin(User $user): bool
    {
        return app(GrantableAccess::class)->isActiveAppAdmin($user);
    }
}
