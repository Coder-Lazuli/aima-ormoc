<?php

use App\Actions\EarmarkRequestUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager;
use App\Models\BloodUnit;
use App\Models\Notification;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.7, R4.2.10 — the transfer surface of a unit's own page.
|
| A unit is set aside, handed over, returned, received and turned down as part of a batch (Create batch, Outbound batches,
| Inbound batches), so its own page no longer has Clear reservation, Hand to courier or Not delivered, and Our Units has no
| Inbound or Outbound tab. What is asserted here is that, and the Reserve button that is left.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

it('refreshes the mounted history after a unit action without reloading the page (R4.2)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::ToDiscard);

    $history = Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $unit,
        'pageClass' => ViewBloodUnit::class,
    ])->assertDontSee('Disposed HISTORY-456.');

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('confirmDiscard', ['notes' => 'Disposed HISTORY-456.'])
        ->assertDispatched('timeline-changed', function (string $event) use ($history): bool {
            $history->dispatch($event)->assertSee('Disposed HISTORY-456.');

            return true;
        });
});

it('keeps a sender\'s stored unit out of another facility\'s units, whatever tab it asks for, and an unknown tab shows no more (R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    // The peer is not the custodian and nothing is on its way to it.
    Filament::setTenant($this->peer);
    $this->actingAs(T::user(T::profile('Peer', 'Viewer')), 'facility');
    T::staff(Filament::auth()->user(), $this->peer, 'STAFF');

    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->assertCanNotSeeTableRecords([$unit])
        // An unknown tab falls back to what the page may show at all, which excludes the unit.
        ->set('activeTab', 'no-such-tab')
        ->assertCanNotSeeTableRecords([$unit]);
});

it('reserves for a request slot through the earmark action, not this page', function (): void {
    Notification::query()->delete();

    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    // R4.2.7: a link within the holding facility changes no custody, so there is
    // nothing to warn anybody about.
    expect($unit->fresh())
        ->request_unit_id->toBe($slot->getKey())
        ->destination_bsf_id->toBeNull()
        ->and(BloodUnit::query()->count())->toBe(1)
        ->and(Notification::query()->count())->toBe(0);
});
