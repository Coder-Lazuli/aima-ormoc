<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BsfScarcityThreshold;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * R5.4 / R8.1 — who may see and who may change a facility's scarcity config.
 *
 * Viewing is deliberately broader than configuring. Any active staff account
 * can read the thresholds and the resulting labels, because the labels are
 * the facility's own operational state; only an ADMINISTRATOR can move the
 * line at which a stockout becomes publicly visible as a call for donations.
 *
 * Tenant-scoped explicitly rather than relying on Filament's default tenancy
 * scoping, so the rule is the same one the domain action enforces and the two
 * cannot disagree.
 */
class BsfScarcityThresholdPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->actingStaffAtTenant($user);
    }

    public function view(User $user, BsfScarcityThreshold $threshold): bool
    {
        return $this->actingStaffAtTenant($user)
            && (int) $threshold->bsf_verified_id === (int) $user->bsfStaffAccount->bsf_verified_id;
    }

    public function update(User $user, BsfScarcityThreshold $threshold): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null
            && $staff->isActive()
            && $staff->role === BsfStaffRole::Administrator->value
            && (int) $staff->bsf_verified_id === (int) $threshold->bsf_verified_id;
    }

    /**
     * The facility-wide and grouped configuration controls: an active
     * ADMINISTRATOR of the signed-in facility.
     */
    public function configure(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null
            && $staff->isActive()
            && $staff->role === BsfStaffRole::Administrator->value
            && $this->actingStaffAtTenant($user);
    }

    /**
     * Nothing else is writable: the 32 rows are provisioned by R3.1, and no
     * column other than threshold/updated_by is
     * configurable.
     */
    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, BsfScarcityThreshold $threshold): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function actingStaffAtTenant(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || $staff->suspended || $staff->bsfVerified?->status !== BsfStatus::Active) {
            return false;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id;
    }
}
