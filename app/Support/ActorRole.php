<?php

namespace App\Support;

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Models\BsfStaffAccount;

class ActorRole
{
    /**
     * Resolve the audit actor_role for a facility staff account from the two
     * orthogonal axes: facility kind (BLOOD_BANK / BLOOD_STATION) x role
     * (ADMINISTRATOR / STAFF). The axes are never collapsed into one column.
     */
    public static function forFacilityStaff(?BsfStaffAccount $staff): AccountRole
    {
        if ($staff === null || $staff->bsfVerified === null) {
            return AccountRole::All;
        }

        $kind = $staff->bsfVerified->kind;
        $isAdministrator = $staff->role === BsfStaffRole::Administrator->value;

        if ($isAdministrator) {
            return $kind === BsfKind::BloodBank
                ? AccountRole::BloodBankAdministrator
                : AccountRole::BloodStationAdministrator;
        }

        return $kind === BsfKind::BloodBank
            ? AccountRole::BloodBankStaff
            : AccountRole::BloodStationStaff;
    }
}
