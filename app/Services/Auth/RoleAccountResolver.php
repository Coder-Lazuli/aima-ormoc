<?php

namespace App\Services\Auth;

use App\Enums\BsfStaffRole;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Enums\RoleContext;
use App\Models\AppAdminAccount;
use App\Models\BsfStaffAccount;
use App\Models\DonorAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;

class RoleAccountResolver
{
    /**
     * Resolve every role that can currently be entered through a Filament panel.
     *
     * The query is intentionally uncached: every switcher render must observe
     * the current account rows (R1.14).
     *
     * Ordered from least to most privileged: donor, facility staff, app
     * administrator. The first one is where a link-based sign-in lands.
     *
     * @return Collection<int, RoleOption>
     */
    public function switchableOptions(User $user): Collection
    {
        return collect([
            $this->donorOption($user),
            $this->facilityStaffOption($user),
            $this->appAdministratorOption($user),
        ])->filter()->values();
    }

    /**
     * The first role the user may actually sign in with right now, or null when
     * they cannot sign in at all (every role suspended, the facility not
     * active, the donor account not active, or the profile blocked). Read fresh
     * from the database. Used wherever a sign-in happens without the login
     * page's own checks (R1.17), and to decide whether account links still
     * have anyone to serve.
     */
    public function firstSignInOption(User $user): ?RoleOption
    {
        $user = $user->fresh(['profile']);

        if ($user === null || $user->profile?->block_status === ProfileBlockStatus::Blocked) {
            return null;
        }

        return $this->switchableOptions($user)->first(
            fn (RoleOption $option): bool => $option->context->panelId() !== null
                && $user->canAccessPanel(Filament::getPanel($option->context->panelId())),
        );
    }

    /**
     * A self-deactivated donor who is not blocked. They cannot enter a panel until they
     * reactivate (R2.1), but account links still work for them so a forgotten password
     * does not strand them; a suspended or blocked person never counts.
     */
    public function hasDeactivatedDonorAccess(User $user): bool
    {
        $user = $user->fresh(['profile']);

        return $user !== null
            && $user->profile?->block_status !== ProfileBlockStatus::Blocked
            && DonorAccount::query()
                ->where('user_id', $user->getKey())
                ->where('active_status', DonorAccountStatus::Deactivated)
                ->exists();
    }

    /** Whether account links still have someone to serve: a sign-in is possible, or a deactivated donor can reactivate. */
    public function canSignInOrReactivate(User $user): bool
    {
        return $this->firstSignInOption($user) !== null || $this->hasDeactivatedDonorAccess($user);
    }

    public function optionFor(User $user, RoleContext $context): ?RoleOption
    {
        return match ($context) {
            RoleContext::AppAdministrator => $this->appAdministratorOption($user),
            RoleContext::FacilityStaff => $this->facilityStaffOption($user),
            RoleContext::Donor => $this->donorOption($user),
        };
    }

    /**
     * R2.1: only an ACTIVE donor account is offered. A deactivated or suspended
     * donor's row is excluded, so the switcher cannot route them into a panel
     * that would immediately refuse them.
     */
    private function donorOption(User $user): ?RoleOption
    {
        $account = DonorAccount::query()
            ->where('user_id', $user->getKey())
            ->active()
            ->first();

        if ($account === null) {
            return null;
        }

        return new RoleOption(
            context: RoleContext::Donor,
            accountId: $account->getKey(),
            label: 'Donor',
            permissionFingerprint: $account->getKey(),
        );
    }

    private function appAdministratorOption(User $user): ?RoleOption
    {
        $account = AppAdminAccount::query()
            ->where('user_id', $user->getKey())
            ->where('suspended', false)
            ->first();

        if ($account === null) {
            return null;
        }

        return new RoleOption(
            context: RoleContext::AppAdministrator,
            accountId: $account->getKey(),
            label: 'App Administrator',
            permissionFingerprint: $account->getKey(),
        );
    }

    private function facilityStaffOption(User $user): ?RoleOption
    {
        $account = BsfStaffAccount::query()
            ->where('user_id', $user->getKey())
            ->where('suspended', false)
            ->whereHas('bsfVerified')
            ->with('bsfVerified')
            ->first();

        if ($account?->bsfVerified === null) {
            return null;
        }

        $role = BsfStaffRole::tryFrom((string) $account->role);

        return new RoleOption(
            context: RoleContext::FacilityStaff,
            accountId: $account->getKey(),
            label: sprintf(
                'BSF %s',
                $role?->getLabel() ?? (string) $account->role,
            ),
            permissionFingerprint: "{$account->getKey()}:{$account->role}",
            tenant: $account->bsfVerified,
        );
    }
}
