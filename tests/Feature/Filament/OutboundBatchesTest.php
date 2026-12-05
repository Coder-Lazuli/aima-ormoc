<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\ManageBatchUnits;
use App\Filament\Facility\Resources\Batches\RelationManagers\BatchHistoryRelationManager;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\Pages\ViewOutboundBatch;
use App\Filament\Facility\Resources\OutboundBatches\RelationManagers\BatchUnitsRelationManager;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Filament\Infolist\Components\BatchProgressionEntry;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BsfStaffAccount;
use App\Support\ShortCode;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 (slice 1a) — a batch's page as the sender sees it: the batch as it stands, its units (released or moved
| while it is open), its history, and handing it to the courier or returning it. Batches (BatchesListTest) lists them.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function unitFor(object $test, BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status);
}

function makeBatch(object $test, array $units, ?int $destination = null): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->staff, $destination ?? $test->peer->bsf_id, collect($units)->map->getKey()->all())['batch'];
}

function viewBatch(BloodBatch $batch)
{
    return Livewire::test(ViewOutboundBatch::class, ['record' => $batch->getKey()]);
}

function unitsOf(BloodBatch $batch)
{
    return Livewire::test(BatchUnitsRelationManager::class, ['ownerRecord' => $batch->fresh(), 'pageClass' => ViewOutboundBatch::class]);
}

it('closes a batch to another facility: its page is not found (R7.4)', function (): void {
    $batch = makeBatch($this, [unitFor($this)]);

    $stranger = T::facility('Third Blood Bank');
    T::staff($strangerUser = T::user(T::profile('Third', 'Clerk')), $stranger, 'STAFF');
    $this->actingAs($strangerUser, 'facility');
    Filament::setTenant($stranger);

    Livewire::test(ViewOutboundBatch::class, ['record' => $batch->getKey()])->assertNotFound();
});

it('hands a batch to the courier from its page, and is disabled with the reason while it cannot go (B92, R4.2.10)', function (): void {
    $screening = unitFor($this, BloodUnitStatus::Quarantined);
    $batch = makeBatch($this, [unitFor($this), $screening]);

    viewBatch($batch)
        ->assertActionVisible('dispatch')
        ->assertActionDisabled('dispatch')
        ->assertActionHidden('returnToStock');

    // The unit still in screening is taken out with Manage units, and then the batch can go.
    Livewire::withQueryParams(['batch' => $batch->getKey()])->test(ManageBatchUnits::class)
        ->fillForm(['units' => array_values(array_diff($batch->units()->pluck('serial_number')->all(), [(string) $screening->getKey()])), 'reason' => 'Not ready.'])
        ->call('submit')
        ->assertNotified('Batch '.$batch->reference().': 1 unit taken out');

    viewBatch($batch)
        ->assertActionEnabled('dispatch')
        ->callAction('dispatch', ['notes' => 'Courier: Ana.'])
        ->assertNotified('Batch handed to the courier')
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::InTransit);

    // A courier has it: Hand to courier is gone and the way back is the return; the units are no longer changeable (shown,
    // disabled with the reason).
    viewBatch($batch)
        ->assertActionHidden('dispatch')
        ->assertActionEnabled('returnToStock');

    unitsOf($batch)->assertActionDisabled(TestAction::make('manageUnits')->table());
});

it('cancels a batch from its page with a reason while it is open, and offers it no more once a courier has it or it has ended (R4.2.10)', function (): void {
    $unit = unitFor($this);
    $batch = makeBatch($this, [unitFor($this), $unit]);

    viewBatch($batch)
        ->assertActionVisible('cancelBatch')
        ->callAction('cancelBatch', ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    viewBatch($batch)
        ->callAction('cancelBatch', ['reason' => 'Not needed.'])
        ->assertNotified('Batch cancelled')
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($unit->fresh()->batch_id)->toBeNull();

    viewBatch($batch->fresh())->assertActionHidden('cancelBatch');

    // With the courier it is gone: the way back is Not delivered.
    $moving = app(DispatchBatchAction::class)->handle(makeBatch($this, [unitFor($this)]), $this->staff);

    viewBatch($moving)->assertActionHidden('cancelBatch')->assertActionVisible('returnToStock');
});

it('lists every unit handed over with the batch: Received (by whom) for one the receiver took in, Returned to stock for one taken back (R4.2.10, R7.4)', function (): void {
    $peerStaff = BsfStaffAccount::query()->where('bsf_verified_id', $this->peer->getKey())->firstOrFail();
    $taken = unitFor($this);
    $left = unitFor($this);
    $batch = app(DispatchBatchAction::class)->handle(makeBatch($this, [$taken, $left]), $this->staff);

    app(ReceiveTransferredUnitAction::class)->handle($taken->fresh(), $this->peer, $peerStaff);

    expect(BatchUnitsRelationManager::getBadge($batch->fresh(), ViewOutboundBatch::class))->toBe('2');

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $taken->getKey())->where('bsf_verified_id', $this->bank->getKey())->firstOrFail();

    // The unit still with the courier is the batch's, the other is received (and by whom), and opens the record of its handover.
    unitsOf($batch)
        ->assertSee(ShortCode::of($taken->getKey()))
        ->assertSee(ShortCode::of($left->getKey()))
        ->assertSee('Received')
        ->assertSee('by Receiving Blood Bank')
        ->assertSeeHtml(TransferredUnitResource::getUrl('view', ['record' => $snapshot]));

    // The sender takes the rest back: it is still listed, as taken back and not as received.
    app(ReturnBatchAction::class)->handle($batch->fresh(), $this->staff);

    expect(BatchUnitsRelationManager::getBadge($batch->fresh(), ViewOutboundBatch::class))->toBe('2');

    unitsOf($batch)
        ->assertSee(ShortCode::of($taken->getKey()))
        ->assertSee(ShortCode::of($left->getKey()))
        ->assertSee('Received')
        ->assertSee('Returned to stock');
});

it('keeps listing a unit that left the network with the batch after it comes back into the system (R4.2.10, R4.2.7)', function (): void {
    $peerStaff = BsfStaffAccount::query()->where('bsf_verified_id', $this->peer->getKey())->firstOrFail();
    $unit = unitFor($this);
    $batch = app(DispatchBatchAction::class)->handle(makeBatch($this, [$unit], T::unverifiedFacility()->bsf_id), $this->staff);

    // It comes back through a verified facility's receipt: out of the batch, and held by that facility.
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $peerStaff, nonReactiveConfirmed: true);

    expect($unit->fresh()->batch_id)->toBeNull()
        ->and(BatchUnitsRelationManager::getBadge($batch->fresh(), ViewOutboundBatch::class))->toBe('1');

    unitsOf($batch)
        ->assertSee(ShortCode::of($unit->getKey()))
        ->assertSee('Back in the system');
});

it('still lists the units of a batch handed to a facility outside the network, which is closed at the handoff (R4.2.10, R4.2.7)', function (): void {
    $unit = unitFor($this);
    $outside = T::unverifiedFacility();
    $batch = app(DispatchBatchAction::class)->handle(makeBatch($this, [$unit], $outside->bsf_id), $this->staff);

    expect($batch->status)->toBe(BloodBatchStatus::Closed)
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and(BatchUnitsRelationManager::getBadge($batch->fresh(), ViewOutboundBatch::class))->toBe('1');

    // The unit is listed, as it is: transferred out of the system.
    unitsOf($batch)
        ->assertSee(ShortCode::of($unit->getKey()))
        ->assertSee('Transferred out of system');
});

it('lets a unit that was handed over in one batch go into a new one later, and keeps it in the record of the first (R4.2.10, R4.2.7)', function (): void {
    $peerStaff = BsfStaffAccount::query()->where('bsf_verified_id', $this->peer->getKey())->firstOrFail();

    // Handed over in a batch, not delivered, back in stock and sent again: the unit is in the second batch only, and both list it.
    $unit = unitFor($this);
    $first = app(DispatchBatchAction::class)->handle(makeBatch($this, [$unit]), $this->staff);
    app(ReturnBatchAction::class)->handle($first->fresh(), $this->staff);
    $second = makeBatch($this, [$unit->fresh()]);

    expect($unit->fresh()->batch_id)->toBe($second->getKey());

    unitsOf($first)->assertSee(ShortCode::of($unit->getKey()))->assertSee('Returned to stock');
    unitsOf($second)->assertSee(ShortCode::of($unit->getKey()));

    // Out of the network in a batch, back through a verified facility's receipt (as a unit added from outside comes in too),
    // and then in a new batch of that facility's: not restricted by the batch it left in.
    $gone = unitFor($this);
    $outside = app(DispatchBatchAction::class)->handle(makeBatch($this, [$gone], T::unverifiedFacility()->bsf_id), $this->staff);
    app(ReceiveTransferredUnitAction::class)->handle($gone->fresh(), $this->peer, $peerStaff, nonReactiveConfirmed: true);
    $again = app(AddUnitsToBatchAction::class)->handle($peerStaff, $this->bank->bsf_id, [(string) $gone->getKey()])['batch'];

    expect($gone->fresh()->batch_id)->toBe($again->getKey())
        ->and($gone->fresh()->status)->toBe(BloodUnitStatus::Stored);

    unitsOf($outside)->assertSee(ShortCode::of($gone->getKey()))->assertSee('Back in the system');
});

it('reads the history as a timeline: the batch events and the unit entries together, each unit named on its card, and the receiving staff and notes left out (R4.2.10, R7.4)', function (): void {
    $peerStaff = BsfStaffAccount::query()->where('bsf_verified_id', $this->peer->getKey())->firstOrFail();
    $taken = unitFor($this);
    $batch = app(DispatchBatchAction::class)->handle(makeBatch($this, [$taken, unitFor($this)]), $this->staff);

    app(ReceiveTransferredUnitAction::class)->handle($taken->fresh(), $this->peer, $peerStaff, notes: 'Arrived warm, SECRET-NOTE.');

    $history = Livewire::test(BatchHistoryRelationManager::class, ['ownerRecord' => $batch->fresh(), 'pageClass' => ViewOutboundBatch::class])
        ->assertSee('Batch created for')
        ->assertSee('Receipt confirmed by the receiving facility.')
        // The unit the entry is about is named on its card, and opens this facility's record of handing it over.
        ->assertSee('Unit '.ShortCode::of($taken->getKey()));

    expect($history->html())->not->toContain('SECRET-NOTE')
        ->and($history->html())->not->toContain($peerStaff->user->name);
});

it('returns a batch whose delivery failed to stock from its page', function (): void {
    $unit = unitFor($this);
    $batch = app(DispatchBatchAction::class)->handle(makeBatch($this, [$unit]), $this->staff);

    viewBatch($batch)
        ->callAction('returnToStock', ['notes' => 'Road closed.'])
        ->assertNotified('Batch returned to stock');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Closed)
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->fresh()->batch_id)->toBeNull();
});

it('disables Manage units and Move units, with the reason, once a courier has the batch (B92)', function (): void {
    $unit = unitFor($this);
    $batch = app(DispatchBatchAction::class)->handle(makeBatch($this, [$unit]), $this->staff);

    unitsOf($batch)
        ->assertActionDisabled(TestAction::make('manageUnits')->table())
        ->assertActionDisabled(TestAction::make('moveUnits')->table());
});

it('shows the batch on a unit\'s page, and refuses to reserve a unit that is in one (R4.2.10, B92)', function (): void {
    $unit = unitFor($this);
    $batch = makeBatch($this, [unitFor($this), $unit]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()]);

    $page->assertSee($batch->reference());

    // The batch opens from the Batch row and from Reserved for, the facility the unit is reserved for.
    expect(substr_count($page->html(), OutboundBatchResource::getUrl('view', ['record' => $batch])))->toBeGreaterThanOrEqual(2)
        ->and($unit->fresh()->reservationBlockReason('reserving'))->toContain('in batch '.$batch->reference());
});

it('leaves Reserved for as it was on a unit reserved with this facility\'s own request: no batch to open (R4.2.10)', function (): void {
    $request = T::request($this->bank, $this->staff, 'O', 'POSITIVE', published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_unit_id' => $slot->getKey()]);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertSee('A blood request');

    expect($page->html())->not->toContain('/outbound-batches/');
});

it('shows the sender the batch\'s history with its units\' events, and how far along an open batch is (R4.2.10)', function (): void {
    $stored = unitFor($this);
    $screening = unitFor($this, BloodUnitStatus::Quarantined);
    $batch = makeBatch($this, [$stored, $screening]);

    viewBatch($batch)
        ->assertSuccessful()
        ->assertSee('1 of 2 still in screening.')
        // The units and the history are tabs beside the overview.
        ->assertSee('Overview')
        ->assertSee('History')
        ->assertSee($batch->getKey());

    Livewire::test(BatchHistoryRelationManager::class, ['ownerRecord' => $batch->fresh(), 'pageClass' => ViewOutboundBatch::class])
        ->assertSee('Batch created for')
        ->assertSee('Added to batch');
});

it('draws the batch\'s progression on its page, as the sender reads it (R4.2.12)', function (): void {
    $page = viewBatch(makeBatch($this, [unitFor($this)]))->instance();
    $entry = collect($page->getSchema('infolist')->getFlatComponents())->first(fn ($component): bool => $component instanceof BatchProgressionEntry);

    expect($entry)->not->toBeNull()
        ->and(collect($entry->progression()->steps)->pluck('label')->all())->toBe(['Created', 'Screened', 'Hand to courier', 'Received']);
});
