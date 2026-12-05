<?php

namespace App\Policies;

use App\Models\BsfContact;
use App\Models\User;

/**
 * R3.7: an app admin lists the public contacts of every verified facility and revokes any of
 * them. Facility administrators add and remove their own through BsfVerifiedPolicy.
 */
class BsfContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->appAdminAccount()->exists()
            && $user->appAdminAccount->suspended === false;
    }

    public function view(User $user, BsfContact $contact): bool
    {
        return $this->viewAny($user);
    }

    public function revoke(User $user, BsfContact $contact): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, BsfContact $contact): bool
    {
        return false;
    }

    public function delete(User $user, BsfContact $contact): bool
    {
        return false;
    }
}
