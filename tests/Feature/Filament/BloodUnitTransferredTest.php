<?php

use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager;
use App\Filament\Facility\Resources\TransferredUnits\Pages\ViewTransferredUnit;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodUnitCustodySnapshot;
use App\Services\BloodUnits\CustodyGaps;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R7.4 — a facility sees a unit it has handed over as it held it when it let it go, plus its own
 * timeline entries, and nothing of what has become of it since: not where it went, nor whether it
 * has come back. A unit that leaves and returns to the same facility shows a gap.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Sender')), $this->bank, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Clerk', 'Receiver')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staff->user, 'facility');
    Filament::setTenant($this->bank);
});

function tabSerials(string $tab): array
{
    return Livewire::test(ListBloodUnits::class)
        ->set('activeTab', $tab)
        ->instance()
        ->getTableRecords()
        ->pluck('serial_number')
        ->all();
}

it('shows a unit sent outside the network as transferred, as it was when it left, whatever happens to it next (R7.4)', function (): void {
    $unverified = T::unverifiedFacility();
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => $unverified->bsf_id]);

    app(TransferBloodUnitAction::class)->dispatch($unit, $this->staff, leavesSystem: true);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();

    expect($snapshot->bsf_verified_id)->toBe($this->bank->getKey())
        ->and($snapshot->status)->toBe('STORED')
        ->and(tabSerials('transferred'))->toBe([$unit->serial_number])
        ->and(tabSerials('all'))->not->toContain($unit->serial_number)
        // The sender is not shown a live page for it.
        ->and($this->staff->user->can('view', $unit->fresh()))->toBeFalse();

    // It comes back through another facility. The sender's view does not change.
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $this->peerStaff);

    expect(tabSerials('transferred'))->toBe([$unit->serial_number])
        ->and(BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->count())->toBe(1)
        ->and(TransferredUnitResource::canView($snapshot))->toBeTrue();

    // The facility opens it, with its own timeline beneath.
    // B76: the screening it had is Passed, never a marker.
    Livewire::test(ViewTransferredUnit::class, ['record' => $snapshot->getKey()])
        ->assertOk()
        ->assertSee('Passed')
        ->assertDontSee('Non-reactive')
        ->assertDontSee('HBsAg')
        ->assertSeeLivewire(TimelineRelationManager::class);
});

it('keeps a unit dispatched to a peer among the sender\'s units until the peer takes it in, then under Transferred (R4.2.7, R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::setAside($unit, $this->peer, $this->staff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff);

    expect(tabSerials('all'))->toBe([$unit->serial_number])
        ->and(tabSerials('transferred'))->toBe([]);

    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $this->peerStaff);

    expect(tabSerials('all'))->toBe([])
        ->and(tabSerials('transferred'))->toBe([$unit->serial_number]);
});

it('takes a unit back out of Transferred when it returns to its sender, and says when it was away (R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::setAside($unit, $this->peer, $this->staff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff);
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $this->peerStaff);

    // The peer sends it back.
    T::setAside($unit->fresh(), $this->bank, $this->peerStaff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->peerStaff);
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->bank, $this->staff);

    $gaps = app(CustodyGaps::class)->forFacility($unit->serial_number, $this->bank->getKey());

    expect(tabSerials('transferred'))->toBe([])
        ->and(tabSerials('stored'))->toBe([$unit->serial_number])
        ->and($gaps)->toHaveCount(1)
        ->and($gaps[0]['until'])->not->toBeNull();
});

it('keeps the history page to the facility that handed the unit over (R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::setAside($unit, $this->peer, $this->staff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff);
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $this->peerStaff);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();

    Filament::setTenant($this->peer);
    $this->actingAs($this->peerStaff->user, 'facility');

    expect(TransferredUnitResource::canView($snapshot))->toBeFalse()
        ->and(TransferredUnitResource::getEloquentQuery()->count())->toBe(0);
});
