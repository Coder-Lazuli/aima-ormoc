<?php

use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\IncomingUnits\Pages\ViewIncomingUnit;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodUnitCustodySnapshot;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R7.4 — a unit has a page for the facility that holds it, a page for the one it is on its way to, and a record for
 * the one that let it go. A page opened before the unit moved is refreshed onto the page the facility may open now,
 * not onto a not found page; a unit the facility never held is still not found.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Sender')), $this->bank, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Clerk', 'Receiver')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
});

function actAs(object $staff, object $facility): void
{
    test()->actingAs($staff->user, 'facility');
    Filament::setTenant($facility);
}

it('sends the sender to its record of the unit when the receiver has taken it in (R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::setAside($unit, $this->peer, $this->staff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff);
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $this->peerStaff);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();

    actAs($this->staff, $this->bank);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->serial_number])
        ->assertRedirect(TransferredUnitResource::getUrl('view', ['record' => $snapshot]));
});

it('sends the sender to its record of a unit sent outside the network, which it is not shown live (R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::unverifiedFacility()->bsf_id]);
    app(TransferBloodUnitAction::class)->dispatch($unit, $this->staff, leavesSystem: true);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();

    actAs($this->staff, $this->bank);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->serial_number])
        ->assertRedirect(TransferredUnitResource::getUrl('view', ['record' => $snapshot]));
});

it('sends the receiver from the incoming page to the unit once it has taken it in, and to Inbound batches when it is no longer coming (R4.2.7, R4.2.10)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::setAside($unit, $this->peer, $this->staff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff);

    actAs($this->peerStaff, $this->peer);
    Livewire::test(ViewIncomingUnit::class, ['record' => $unit->serial_number])->assertOk();

    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $this->peerStaff);

    Livewire::test(ViewIncomingUnit::class, ['record' => $unit->serial_number])
        ->assertRedirect(BloodUnitResource::getUrl('view', ['record' => $unit->serial_number]));

    // A unit it was told was set aside for it, and the sender then took back, opens Inbound batches.
    $withdrawn = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::setAside($withdrawn, $this->peer, $this->staff);
    T::clearReservation($withdrawn->fresh(), $this->staff, notes: 'Needed here.');

    Livewire::test(ViewIncomingUnit::class, ['record' => $withdrawn->serial_number])
        ->assertRedirect(InboundBatchResource::getUrl('index'));
});

it('does not find an incoming unit that was never set aside for the facility, or that does not exist (R7.4)', function (): void {
    $neverOffered = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    actAs($this->peerStaff, $this->peer);

    foreach ([$neverOffered->serial_number, 'MADE-UP-0000'] as $serial) {
        Livewire::test(ViewIncomingUnit::class, ['record' => $serial])->assertNotFound();
    }
});

it('still does not find a unit the facility never held (R7.4)', function (): void {
    $peers = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);

    actAs($this->staff, $this->bank);

    Livewire::test(ViewBloodUnit::class, ['record' => $peers->serial_number])->assertNotFound();
});
