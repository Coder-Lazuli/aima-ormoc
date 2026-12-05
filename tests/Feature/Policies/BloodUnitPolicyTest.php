<?php

use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Policies\BloodUnitPolicy;
use Tests\Support\BloodUnitFixtures as T;

/*
| BloodUnitPolicy — the R4.2.4/R4.2.5 recording abilities.
|
| Both delegate to BloodUnitCustody, so the matrix here is custody's: the unit's
| current custodian, an active account at an active verified facility. No role
| gate and no facility-kind gate — a blood station holds and crossmatches stock
| it did not collect, so custody rather than facility kind is the axis.
|
| The complete matrix lives here rather than in the Filament tests, which assert
| only that the page calls the gate.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->unit = T::unit($this->bank, T::staff(T::user(T::profile()), $this->bank), BloodUnitStatus::Stored);
});

function ability(string $ability, BsfStaffAccount $staff, BloodUnit $unit): bool
{
    return app(BloodUnitPolicy::class)->{$ability}($staff->user, $unit);
}

it('lets the holding facility record a screening or crossmatch result', function (string $ability): void {
    $staff = T::staff(T::user(T::profile()), $this->bank, 'STAFF');

    expect(ability($ability, $staff, $this->unit))->toBeTrue();
})->with(['recordScreening', 'recordCrossmatch']);

it('refuses a facility that does not hold the unit', function (string $ability): void {
    $stranger = T::staff(T::user(T::profile()), T::facility('Other Blood Bank'), 'STAFF');

    expect(ability($ability, $stranger, $this->unit))->toBeFalse();
})->with(['recordScreening', 'recordCrossmatch']);

it('refuses a suspended account even at the holding facility', function (string $ability): void {
    $staff = T::staff(T::user(T::profile()), $this->bank, 'ADMINISTRATOR');
    $staff->update(['suspended' => true]);

    expect(ability($ability, $staff, $this->unit))->toBeFalse();
})->with(['recordScreening', 'recordCrossmatch']);

it('refuses an account at a facility that is no longer active', function (string $ability): void {
    $suspendedBank = BsfVerified::factory()->bloodBank()->create([
        'display_name' => 'Suspended Blood Bank',
        'status' => BsfStatus::Suspended,
    ]);
    $staff = T::staff(T::user(T::profile()), $suspendedBank, 'ADMINISTRATOR');
    $unit = T::unit($suspendedBank, $staff, BloodUnitStatus::Stored);

    expect(ability($ability, $staff, $unit))->toBeFalse();
})->with(['recordScreening', 'recordCrossmatch']);

it('never authorizes an in-place edit, since no unit column is staff-editable', function (): void {
    $staff = T::staff(T::user(T::profile()), $this->bank, 'ADMINISTRATOR');

    expect(app(BloodUnitPolicy::class)->update($staff->user, $this->unit))->toBeFalse();
});

it('has a named permission for adding a unit from outside, held with the same bar as creating one', function (): void {
    $staff = T::staff(T::user(T::profile()), $this->bank, 'STAFF');
    $policy = app(BloodUnitPolicy::class);
    $user = $staff->user;

    expect($policy->create($user))->toBeTrue()
        ->and($policy->addFromOutside($user))->toBeTrue();

    $staff->update(['suspended' => true]);
    $user->unsetRelation('bsfStaffAccount');

    expect($policy->create($user))->toBeFalse()
        ->and($policy->addFromOutside($user))->toBeFalse();
});
