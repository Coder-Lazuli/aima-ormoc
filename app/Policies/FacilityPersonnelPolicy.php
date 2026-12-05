<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Models\FacilityPersonnel;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * Who may see and change a facility's list of personnel: an active ADMINISTRATOR of that facility.
 *
 * Plain staff do not see the list. They meet it only as suggestions in the step fields, so the
 * names of people who have no account are not browsable by everyone at the desk.
 */
class FacilityPersonnelPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->administratorAtTenant($user);
    }

    public function view(User $user, FacilityPersonnel $person): bool
    {
        return $this->administratorOf($user, $person);
    }

    public function create(User $user): bool
    {
        return $this->administratorAtTenant($user);
    }

    public function update(User $user, FacilityPersonnel $person): bool
    {
        return $this->administratorOf($user, $person);
    }

    /** People are removed from use, never deleted from the list. */
    public function delete(User $user, FacilityPersonnel $person): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function administratorOf(User $user, FacilityPersonnel $person): bool
    {
        $staff = $user->bsfStaffAccount;

        return $this->administratorAtTenant($user)
            && (int) $staff->bsf_verified_id === (int) $person->bsf_verified_id;
    }

    private function administratorAtTenant(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || ! $staff->isActive() || $staff->role !== BsfStaffRole::Administrator->value) {
            return false;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id;
    }
}
