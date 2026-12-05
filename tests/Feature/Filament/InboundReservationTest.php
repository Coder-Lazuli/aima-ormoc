<?php

use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\IncomingUnits\IncomingUnitResource;
use App\Filament\Facility\Resources\IncomingUnits\Pages\ViewIncomingUnit;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.7, R4.2.10 — the receiving facility sees a unit set aside for it on a restricted page, reached from its batch (Inbound
| batches), before and after any courier. R7.4: that page is all it sees; the unit's own page stays closed to it. Receiving
| and turning units down are done on the batch, so the page has no action of its own.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->sender = T::facility('Sending Blood Bank');
    $this->senderStaff = T::staff(T::user(T::profile('Sender', 'Staff')), $this->sender, 'ADMINISTRATOR');
    $this->receiver = T::facility('Receiving Blood Bank');
    $this->receiverUser = T::user(T::profile('Receiver', 'Admin'));
    $this->receiverAdmin = T::staff($this->receiverUser, $this->receiver, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->receiverUser, 'facility');
    Filament::setTenant($this->receiver);
});

function offeredToReceiver(): BloodUnit
{
    return T::setAside(
        T::unit(test()->sender, test()->senderStaff, BloodUnitStatus::Stored),
        test()->receiver,
        test()->senderStaff,
    );
}

it('opens a restricted page of an incoming unit for the receiving facility, with its screening result and not the donor (R4.2.7, R7.4)', function (): void {
    $offered = offeredToReceiver();
    $donor = T::donor(T::profile('Zorrilla', 'Zeno'));
    $offered->update([
        'donor_id' => $donor->getKey(),
        'malaria' => false, 'hbsag' => false, 'hiv_ag_ab' => false, 'anti_hcv' => false, 'syphilis_tpha' => false,
        'final_screened_at' => now(),
    ]);

    expect(IncomingUnitResource::getUrl('view', ['record' => $offered]))->toContain($offered->getKey());

    $html = Livewire::test(ViewIncomingUnit::class, ['record' => $offered->getKey()])
        ->assertSuccessful()
        ->html();

    // B76: the result is passed or failed, never a marker.
    expect($html)->toContain('Ready for pickup')
        ->toContain('Passed')
        ->not->toContain('Non-reactive')
        ->not->toContain('HBsAg')
        ->not->toContain('ZORRILLA');
});

it('closes the incoming page to a unit that is not coming to the facility, and to the facility that holds it (R7.4)', function (): void {
    $third = T::facility('Third Blood Bank');
    $forThird = T::setAside(T::unit($this->sender, $this->senderStaff, BloodUnitStatus::Stored), $third, $this->senderStaff);
    $held = T::unit($this->receiver, $this->receiverAdmin, BloodUnitStatus::Stored);

    foreach ([$forThird, $held] as $unit) {
        expect(IncomingUnitResource::canView($unit))->toBeFalse();
    }
});

it('does not name who screened the donation on the incoming page (R7.4)', function (): void {
    $offered = offeredToReceiver();
    $offered->update(['final_screened_by' => 'Nurse Quintanilla', 'final_screened_at' => now()->subDay()]);

    Livewire::test(ViewIncomingUnit::class, ['record' => $offered->getKey()])
        ->assertDontSee('Nurse Quintanilla');
});
