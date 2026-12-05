<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * R5.3 - who may see a drive, and who may change one.
 *
 * Splitting view from mutate is R5.3's own asymmetry, not a convenience: the
 * host's willing-count is visible to any STAFF (TAC15) because a planning
 * signal is not a policy decision, while every mutating action requires an
 * ADMINISTRATOR at the host (EX2). The one exception is the partner half -
 * accepting, declining and withdrawing are ADMINISTRATOR actions at the
 * *partner's* facility (EX3), which is why `acceptPartnership()` takes the
 * acting facility rather than reading it off the drive.
 *
 * `delete()` is false: R5.3 enumerates seven mutating actions and deletion is
 * not among them, and it names cancellation plus reversal as the way a drive
 * stops being live. Refusing the unlisted verb is the conservative reading.
 *
 * Tenant-scoped explicitly rather than leaning on Filament's tenancy scope, so
 * this rule is the same one CreateBloodDriveAction enforces and the two cannot
 * disagree - the pattern BsfScarcityThresholdPolicy already uses for R5.4.
 */
class BloodDrivePolicy
{
    /** R5.3-EX1: hosting is organisational, so any verified BSF may create one. */
    public function create(User $user): bool
    {
        return $this->actingStaffAtTenant($user) !== null;
    }

    public function viewAny(User $user): bool
    {
        return $this->actingStaffAtTenant($user) !== null;
    }

    /**
     * R5.3-EX2: only the host's own administrator may change a drive. A partner
     * has no mutating authority over the host's event, and another facility has
     * no authority at all.
     */
    public function update(User $user, BloodDrive $drive): bool
    {
        $staff = $this->actingStaffAtTenant($user);

        return $staff !== null
            && $staff->role === BsfStaffRole::Administrator->value
            && (int) $drive->headed_by_verified_bsf === (int) $staff->bsf_verified_id;
    }

    public function delete(User $user, BloodDrive $drive): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * R5.3-EX3: accepting, declining and withdrawing are the *partner* facility's
     * own administrator's decision. Deliberately not derived from the drive -
     * the actor is whoever is answering their own invitation.
     */
    public function acceptPartnership(User $user, BloodDrive $drive): bool
    {
        $staff = $this->actingStaffAtTenant($user);

        return $staff !== null
            && $staff->role === BsfStaffRole::Administrator->value
            && $drive->partners()
                ->where('partner_bsf_id', $staff->bsf_verified_id)
                ->exists();
    }

    /**
     * The one definition of "an active staff account acting at this facility",
     * shared with BsfStaffAccount::isActive() so a suspended account or a
     * facility that is no longer ACTIVE fails the same way in every gate.
     */
    private function actingStaffAtTenant(User $user): ?BsfStaffAccount
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || $staff->suspended || $staff->bsfVerified?->status !== BsfStatus::Active) {
            return null;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id ? $staff : null;
    }
}
