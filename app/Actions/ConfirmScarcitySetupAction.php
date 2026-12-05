<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Http\Middleware\RequireScarcitySetup;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * R5.4 — a facility administrator confirms the scarcity thresholds and public
 * settings once, releasing the first-login hold ({@see RequireScarcitySetup}).
 *
 * The values themselves are saved through the configuration actions; this only
 * records that someone with authority has looked at them. Defaults are a valid
 * answer, so no value has to change. No audit entry, like the configuration
 * itself (R5.4: a display setting, not an identity or security event).
 *
 * Written as a single-column query update so it does not pass through the
 * facility model's `updating` hook, which stamps `updated_by` and belongs to the
 * app administrator's management of the facility record.
 */
class ConfirmScarcitySetupAction
{
    /**
     * @throws AuthorizationException when the actor is not an active ADMINISTRATOR of the facility
     */
    public function handle(BsfStaffAccount $actor): BsfVerified
    {
        if (! $actor->isActive() || $actor->role !== BsfStaffRole::Administrator->value) {
            throw new AuthorizationException('Only an administrator of this facility can finish its scarcity setup.');
        }

        BsfVerified::query()
            ->whereKey($actor->bsf_verified_id)
            ->where('scarcity_configured', false)
            ->update(['scarcity_configured' => true]);

        return BsfVerified::query()->findOrFail($actor->bsf_verified_id);
    }
}
