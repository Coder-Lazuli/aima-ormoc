<?php

use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Models\Donor;
use App\Models\DonorAccount;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.4 / R2.1 / R2.2 - the donor directory lists only people it may reach out
| to: a blocked profile withdrew consent and is hidden; a deactivated or
| suspended account only limits the donor's own access, so it stays listed.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

function directoryDonor(string $name, ?string $accountStatus = null, bool $blocked = false): Donor
{
    $profile = T::profile($name);
    $donor = T::donor($profile);

    if ($accountStatus !== null) {
        DonorAccount::factory()->create(['user_id' => T::user($profile)->id, 'active_status' => $accountStatus]);
    }

    if ($blocked) {
        $profile->update(['block_status' => ProfileBlockStatus::Blocked]);
    }

    return $donor;
}

function directoryIds(): array
{
    return DonorResource::getEloquentQuery()->pluck('donors.id')->all();
}

it('lists walk-ins and every account state, and hides only blocked profiles (R4.4)', function (): void {
    $walkIn = directoryDonor('WalkIn');
    $active = directoryDonor('Active', DonorAccountStatus::Active->value);
    $blocked = directoryDonor('Blocked', DonorAccountStatus::Active->value, blocked: true);
    $suspended = directoryDonor('Suspended', DonorAccountStatus::Suspended->value);
    $deactivated = directoryDonor('Deactivated', DonorAccountStatus::Deactivated->value);

    $ids = directoryIds();

    // Suspension and deactivation limit the donor's own access, not what a bank
    // may see to contact them personally.
    expect($ids)->toContain($walkIn->getKey(), $active->getKey(), $suspended->getKey(), $deactivated->getKey())
        ->not->toContain($blocked->getKey());
});

it('hides a blocked walk-in too, since the block is the withdrawal of consent (R2.2)', function (): void {
    $blockedWalkIn = directoryDonor('BlockedWalkIn', blocked: true);

    expect(directoryIds())->not->toContain($blockedWalkIn->getKey());
});

it('counts a suspended or deactivated donor as eligible by deferral and interval alone (R4.4)', function (): void {
    $suspended = directoryDonor('Suspended', DonorAccountStatus::Suspended->value);
    $deactivated = directoryDonor('Deactivated', DonorAccountStatus::Deactivated->value);

    $eligible = Donor::query()->currentlyEligible()->pluck('donors.id')->all();

    expect($eligible)->toContain($suspended->getKey(), $deactivated->getKey());
});
