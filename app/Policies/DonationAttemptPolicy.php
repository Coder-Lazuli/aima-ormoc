<?php

namespace App\Policies;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use Filament\Facades\Filament;

/**
 * R4.1 facility side. R4.1 is a bank-only workflow (D1), so every ability
 * requires the actor to be a non-suspended blood bank staff account; for
 * record-level abilities the actor's facility must hold the attempt's blood
 * bank.
 */
class DonationAttemptPolicy
{
    private function actingBankStaff(User $user): ?BsfStaffAccount
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || $staff->suspended || ! $staff->canPerformBankOnlyActions()) {
            return null;
        }

        if ($staff->bsfVerified?->status !== BsfStatus::Active) {
            return null;
        }

        return $staff;
    }

    private function staffHoldsAttempt(BsfStaffAccount $staff, DonationAttempt $attempt): bool
    {
        return (int) $staff->bsf_verified_id === (int) $attempt->blood_bank_id;
    }

    public function viewAny(User $user): bool
    {
        $staff = $this->actingBankStaff($user);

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

    /**
     * R2.2: a blocked donor withdrew consent to processing, so their attempts are forbidden to staff
     * and open, read-only, only to the administrators who may lift the block (and only at their own bank).
     */
    public function view(User $user, DonationAttempt $attempt): bool
    {
        $staff = $this->actingBankStaff($user);

        if ($staff === null || ! $this->staffHoldsAttempt($staff, $attempt)) {
            return false;
        }

        $profile = $attempt->donor?->profile;

        return $profile?->block_status !== ProfileBlockStatus::Blocked
            || ($profile !== null && app(ManageableAccounts::class)->canLiftBlock($user, $profile));
    }

    public function update(User $user, DonationAttempt $attempt): bool
    {
        $staff = $this->actingBankStaff($user);

        return $staff !== null
            && $this->staffHoldsAttempt($staff, $attempt)
            && $attempt->donor?->profile?->block_status !== ProfileBlockStatus::Blocked;
    }

    /**
     * Ability wiring for all attempt stage actions (pass a stage, defer,
     * cancel). Called via Action::authorize('recordStage') which prepends the
     * record.
     */
    public function recordStage(User $user, DonationAttempt $attempt): bool
    {
        return $this->update($user, $attempt);
    }

    /**
     * R4.2.4 — lifting a deferral. Any active ADMINISTRATOR of the facility that
     * recorded the deferral (the one holding the attempt that set it) may lift
     * it, and nobody else: not plain staff, and not an administrator of another
     * facility, who can see that the donor is deferred but did not defer them.
     * LiftDeferralAction re-checks all of it independently — this only decides
     * whether the button appears.
     *
     * Scoped to the attempt that actually deferred the donor, so the button
     * never appears on an unrelated visit.
     */
    public function liftDeferral(User $user, DonationAttempt $attempt): bool
    {
        $staff = $this->actingBankStaff($user);

        if ($staff === null || $staff->role !== BsfStaffRole::Administrator->value || ! $this->staffHoldsAttempt($staff, $attempt)) {
            return false;
        }

        $donor = $attempt->donor;

        return $donor !== null
            && $donor->deferral_status !== null
            && (int) $donor->deferral_source_attempt_id === (int) $attempt->getKey();
    }

    /**
     * R4.2.4, B76 — revealing a donation's screening markers. Any active ADMINISTRATOR of the blood bank that recorded
     * the donation (the one holding its attempt), for an attempt they may open (so the blocked-donor rule of R2.2
     * holds). Plain staff, and the administrators of any other facility, never see the markers.
     * RevealScreeningResultAction re-checks all of it independently.
     */
    public function revealScreening(User $user, DonationAttempt $attempt): bool
    {
        $staff = $this->actingBankStaff($user);

        return $staff !== null
            && $staff->role === BsfStaffRole::Administrator->value
            && $this->view($user, $attempt);
    }

    public function delete(User $user, DonationAttempt $attempt): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
