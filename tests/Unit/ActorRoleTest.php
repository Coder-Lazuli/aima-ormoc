<?php

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Support\ActorRole;

function staffAt(BsfKind $kind, ?string $role): BsfStaffAccount
{
    $facility = new BsfVerified(['kind' => $kind]);

    return (new BsfStaffAccount(['role' => $role]))
        ->setRelation('bsfVerified', $facility);
}

it('maps a blood-bank staff member to BLOOD_BANK_STAFF', function (): void {
    expect(ActorRole::forFacilityStaff(staffAt(BsfKind::BloodBank, 'STAFF')))
        ->toBe(AccountRole::BloodBankStaff);
});

it('maps a blood-bank administrator to BLOOD_BANK_ADMINISTRATOR', function (): void {
    expect(ActorRole::forFacilityStaff(staffAt(BsfKind::BloodBank, 'ADMINISTRATOR')))
        ->toBe(AccountRole::BloodBankAdministrator);
});

it('maps a blood-station staff member to BLOOD_STATION_STAFF', function (): void {
    expect(ActorRole::forFacilityStaff(staffAt(BsfKind::BloodStation, 'STAFF')))
        ->toBe(AccountRole::BloodStationStaff);
});

it('maps a blood-station administrator to BLOOD_STATION_ADMINISTRATOR', function (): void {
    expect(ActorRole::forFacilityStaff(staffAt(BsfKind::BloodStation, 'ADMINISTRATOR')))
        ->toBe(AccountRole::BloodStationAdministrator);
});

it('returns ALL when no staff account is provided', function (): void {
    expect(ActorRole::forFacilityStaff(null))->toBe(AccountRole::All);
});

it('returns ALL when the staff account has no facility', function (): void {
    $staff = (new BsfStaffAccount(['role' => 'ADMINISTRATOR']))
        ->setRelation('bsfVerified', null);

    expect(ActorRole::forFacilityStaff($staff))->toBe(AccountRole::All);
});
