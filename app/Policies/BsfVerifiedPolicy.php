<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BsfVerified;
use App\Models\User;

class BsfVerifiedPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->appAdminAccount()->exists()
            && $user->appAdminAccount->suspended === false;
    }

    public function view(User $user, BsfVerified $bsf): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /**
     * D4 / R3.1 facility side: app admins may always update; a facility
     * ADMINISTRATOR may update only their own active, non-suspended facility.
     */
    public function update(User $user, BsfVerified $bsf): bool
    {
        if ($this->viewAny($user)) {
            return true;
        }

        return $this->updateFacilityProfile($user, $bsf);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateFacilityProfile(User $user, BsfVerified $bsf, array $data = []): bool
    {
        if (array_key_exists('status', $data)) {
            $status = $data['status'] instanceof BsfStatus ? $data['status']->value : $data['status'];

            if ($status !== $bsf->status->value) {
                return false;
            }
        }

        $staff = $user->bsfStaffAccount;

        return $staff !== null
            && ! $staff->suspended
            && $staff->role === BsfStaffRole::Administrator->value
            && (int) $staff->bsf_verified_id === (int) $bsf->id
            && $bsf->status === BsfStatus::Active;
    }

    /** R3.7: the facility's own active administrators add and remove its public contacts. */
    public function manageContacts(User $user, BsfVerified $bsf): bool
    {
        return $this->updateFacilityProfile($user, $bsf);
    }

    public function delete(User $user, BsfVerified $bsf): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, BsfVerified $bsf): bool
    {
        return $this->viewAny($user);
    }

    public function forceDelete(User $user, BsfVerified $bsf): bool
    {
        return $this->viewAny($user);
    }
}
