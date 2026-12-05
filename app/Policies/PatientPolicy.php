<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Models\Patient;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * R5.6 (drafted, B166): who may see and change a facility's list of patients: an active ADMINISTRATOR of that facility.
 *
 * Plain staff do not browse the list. They meet it only in the picker of the request form, where any staff member may add a patient.
 * Nobody outside the facility reads it, and a patient is never deleted from the page (a merged duplicate is deleted by the merge).
 */
class PatientPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->administratorAtTenant($user);
    }

    public function view(User $user, Patient $patient): bool
    {
        return $this->administratorOf($user, $patient);
    }

    public function create(User $user): bool
    {
        return $this->administratorAtTenant($user);
    }

    public function update(User $user, Patient $patient): bool
    {
        return $this->administratorOf($user, $patient);
    }

    public function delete(User $user, Patient $patient): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function administratorOf(User $user, Patient $patient): bool
    {
        $staff = $user->bsfStaffAccount;

        return $this->administratorAtTenant($user)
            && (int) $staff->bsf_verified_id === (int) $patient->bsf_verified_id;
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
