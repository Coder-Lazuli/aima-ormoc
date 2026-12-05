<?php

use App\Actions\EarmarkRequestUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.3 — on a unit's page Split is shown but disabled while the unit is reserved. Releasing a linked unit from its request is
| the request's (its slot menu, BloodRequestSlotActionsTest), not the unit page's.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->peer = T::facility('Requesting Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');
    $this->peerAdmin = T::staff(T::user(T::profile('Requester', 'Admin')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function linkedUnitAtBank(): array
{
    $slot = T::requestUnit(T::request(test()->peer, test()->peerAdmin, published: true), 'WHOLE_BLOOD');
    $unit = T::unit(test()->bank, test()->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), test()->bank, test()->staff);

    return [$unit->refresh(), $slot->refresh()];
}

it('shows Split disabled on a reserved unit, and enabled once it is free (R4.2.3)', function (): void {
    $free = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $forFacility = T::setAside(T::unit($this->bank, $this->staff, BloodUnitStatus::Stored), $this->peer, $this->staff);
    [$linked] = linkedUnitAtBank();

    Livewire::test(ViewBloodUnit::class, ['record' => $free->getKey()])->assertActionVisible('aliquot')->assertActionEnabled('aliquot');

    foreach ([$forFacility, $linked] as $reserved) {
        Livewire::test(ViewBloodUnit::class, ['record' => $reserved->getKey()])->assertActionVisible('aliquot')->assertActionDisabled('aliquot');
    }
});
