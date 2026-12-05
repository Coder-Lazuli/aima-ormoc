<?php

namespace App\Services\Notifications;

use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Support\ActorRole;

/**
 * R3.1 / R3.3 audience resolution for one facility: the staff accounts that
 * should be notified, each carrying the audit role its facility kind and staff
 * role imply.
 *
 * The two axes are independent, and both are load-bearing:
 *
 * - `administratorsOnly` narrows to ADMINISTRATOR-role staff. R3.1 scopes the
 *   facility-lifecycle notices to the facility's administrators.
 * - `operatingOnly` drops suspended accounts and staff at a decommissioned facility, but keeps staff of a suspended one.
 * - `activeOnly` drops suspended accounts and staff at a non-ACTIVE facility.
 *   The facility-lifecycle notices deliberately do NOT set this: a suspended
 *   administrator still has to learn that their facility went down, and the
 *   notice is built after the status change that made the facility inactive.
 */
class FacilityAudience
{
    /**
     * @return list<NotificationRecipient>
     */
    public function for(
        BsfVerified $facility,
        bool $administratorsOnly = false,
        bool $activeOnly = false,
        bool $operatingOnly = false,
    ): array {
        return BsfStaffAccount::query()
            ->with(['user', 'bsfVerified'])
            ->when($activeOnly, fn ($query) => $query->active())
            // A suspended facility still operates (it only cannot sign in), so its staff still get what is addressed
            // to it, waiting for when it is reactivated; a decommissioned facility's do not.
            ->when($operatingOnly, fn ($query) => $query
                ->where('suspended', false)
                ->whereHas('bsfVerified', fn ($facilityQuery) => $facilityQuery->where('status', '!=', BsfStatus::Decommissioned)))
            ->forFacility($facility->getKey())
            ->when(
                $administratorsOnly,
                fn ($query) => $query->where('role', BsfStaffRole::Administrator->value),
            )
            ->get()
            ->map(fn (BsfStaffAccount $account): ?NotificationRecipient => $account->user === null
                ? null
                : new NotificationRecipient($account->user, ActorRole::forFacilityStaff($account)))
            ->filter()
            ->values()
            ->all();
    }
}
