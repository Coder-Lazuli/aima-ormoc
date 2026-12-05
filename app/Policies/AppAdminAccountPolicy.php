<?php

namespace App\Policies;

use App\Enums\ProfileBlockStatus;
use App\Models\AppAdminAccount;
use App\Models\User;

/**
 * R3.5. Any active (non-suspended) app admin may manage admin accounts.
 * Two hard rules: an admin can never suspend their own account, and the last
 * active admin account cannot be suspended.
 */
class AppAdminAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    public function update(User $user, AppAdminAccount $account): bool
    {
        return $this->isActiveAdmin($user) && ! $this->isBlocked($account);
    }

    public function suspend(User $user, AppAdminAccount $account): bool
    {
        if (! $this->isActiveAdmin($user) || $this->isBlocked($account)) {
            return false;
        }

        if ((int) $account->user_id === (int) $user->id) {
            return false;
        }

        return $account->suspended || AppAdminAccount::query()
            ->where('suspended', false)
            ->where('id', '!=', $account->id)
            ->exists();
    }

    public function reactivate(User $user, AppAdminAccount $account): bool
    {
        return $this->isActiveAdmin($user) && ! $this->isBlocked($account);
    }

    /** A blocked person is read-only (R2.2). */
    private function isBlocked(AppAdminAccount $account): bool
    {
        return $account->user?->profile?->block_status === ProfileBlockStatus::Blocked;
    }

    private function isActiveAdmin(User $user): bool
    {
        return $user->appAdminAccount !== null
            && $user->appAdminAccount->suspended === false;
    }
}
