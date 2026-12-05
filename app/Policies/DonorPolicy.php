<?php

namespace App\Policies;

use App\Enums\BsfStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\Donor;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use Filament\Facades\Filament;

/**
 * Donor access gate for the facility panel's R4.4 donor directory and the
 * R1.1 walk-in intake form. Both are blood-bank-only: a non-suspended staff
 * account whose facility is an ACTIVE blood bank and whose panel tenant is
 * that same facility. Mirrors DonationAttemptPolicy's acting-staff check, so
 * a blood station has no donor-collection surface at all.
 */
class DonorPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->actingBankStaff($user);
    }

    public function create(User $user): bool
    {
        return $this->actingBankStaff($user);
    }

    /**
     * R8.1's donor landing page. Same blood-bank-only gate as the directory it
     * sits beside — the two are the same read on the same records, one as a
     * list and one as a single matched donor.
     */
    public function view(User $user, Donor $donor): bool
    {
        if (! $this->actingBankStaff($user)) {
            return false;
        }

        // R2.2: a blocked donor withdrew consent to processing. Staff cannot reach their page; the
        // administrators who may lift the block can, to identify them and do so (and nothing else).
        $profile = $donor->profile;

        return $profile?->block_status !== ProfileBlockStatus::Blocked
            || ($profile !== null && app(ManageableAccounts::class)->canLiftBlock($user, $profile));
    }

    private function actingBankStaff(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || $staff->suspended || ! $staff->canPerformBankOnlyActions()) {
            return false;
        }

        if ($staff->bsfVerified?->status !== BsfStatus::Active) {
            return false;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id;
    }
}
