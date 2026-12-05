<?php

namespace App\Services\Access;

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BsfVerified;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;

/**
 * R1.16: which accesses an actor may grant while registering a user.
 *
 * Checked per grant against the stored facts only (account role + facility),
 * never against the derived 4-way notification label (AGENTS.md §5). The same
 * answers drive the options the form offers and the server-side enforcement in
 * RegisterAccountAction, so the two cannot drift apart.
 */
class GrantableAccess
{
    /**
     * Whether the actor is acting as an app admin. Someone who also works at a facility acts as
     * their facility access inside the facility panel, and as an app admin only in the admin panel.
     */
    public function isActiveAppAdmin(User $actor): bool
    {
        return $actor->appAdminAccount !== null
            && $actor->appAdminAccount->suspended === false
            && Filament::getCurrentPanel()?->getId() !== 'facility';
    }

    public function canGrantAppAdmin(User $actor): bool
    {
        return $this->isActiveAppAdmin($actor);
    }

    /**
     * Donor access is the blood banks' to give (R4.4: donors are not a blood station's to
     * manage): an active app admin, or active staff of a blood bank.
     */
    public function canGrantDonor(User $actor): bool
    {
        return $this->isActiveAppAdmin($actor)
            || ($actor->bsfStaffAccount?->isActive() === true
                && $actor->bsfStaffAccount->bsfVerified?->kind === BsfKind::BloodBank);
    }

    /**
     * Active verified facilities the actor may grant BSF staff access for:
     * every one for an app admin, only their own for an active facility
     * ADMINISTRATOR (R3.3), none otherwise.
     *
     * @return Collection<int, BsfVerified>
     */
    public function facilitiesFor(User $actor): Collection
    {
        $query = BsfVerified::query()
            ->where('status', BsfStatus::Active)
            ->orderBy('display_name');

        if ($this->isActiveAppAdmin($actor)) {
            return $query->get();
        }

        $staff = $actor->bsfStaffAccount;

        if (
            $staff === null
            || ! $staff->isActive()
            || $staff->role !== BsfStaffRole::Administrator->value
        ) {
            return collect();
        }

        return $query->whereKey($staff->bsf_verified_id)->get();
    }

    /**
     * Whether this actor can give BSF staff access at all: an active app admin, or an
     * active administrator of their facility. Whether there is a facility to give it
     * for right now is a separate question (facilitiesFor()).
     */
    public function mayGrantBsfStaff(User $actor): bool
    {
        if ($this->isActiveAppAdmin($actor)) {
            return true;
        }

        $staff = $actor->bsfStaffAccount;

        return $staff !== null && $staff->isActive() && $staff->role === BsfStaffRole::Administrator->value;
    }

    public function canGrantBsfStaff(User $actor, int $bsfVerifiedId): bool
    {
        return $this->facilitiesFor($actor)->contains(
            fn (BsfVerified $facility): bool => (int) $facility->id === $bsfVerifiedId,
        );
    }

    public function canGrantAnything(User $actor): bool
    {
        return $this->canGrantAppAdmin($actor)
            || $this->canGrantDonor($actor)
            || $this->facilitiesFor($actor)->isNotEmpty();
    }
}
