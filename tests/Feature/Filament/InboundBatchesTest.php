<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\RelationManagers\BatchHistoryRelationManager;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\InboundBatches\Pages\ReceiveBatchUnits;
use App\Filament\Facility\Resources\InboundBatches\Pages\TurnDownBatchUnits;
use App\Filament\Facility\Resources\InboundBatches\Pages\ViewInboundBatch;
use App\Filament\Facility\Resources\InboundBatches\RelationManagers\InboundBatchUnitsRelationManager;
use App\Filament\Infolist\Components\BatchProgressionEntry;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 (slice 1b) — a batch's page as the receiving facility sees it (R7.4), scanning the
| units in, and turning units down. Our Units has no Inbound or Outbound tab (R4.2.10).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->sender = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->peerUser = T::user(T::profile('Receiver', 'Staff'));
    $this->peerStaff = T::staff($this->peerUser, $this->peer, 'STAFF');
    $this->adminUser = T::user(T::profile('Receiver', 'Admin'));
    $this->peerAdmin = T::staff($this->adminUser, $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->peerUser, 'facility');
    Filament::setTenant($this->peer);
});

function inbpUnit(object $test, BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->sender, $status);
}

function inbpOpen(object $test, array $units): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->sender, $test->peer->bsf_id, collect($units)->map->getKey()->all())['batch'];
}

function inbpSent(object $test, array $units): BloodBatch
{
    return app(DispatchBatchAction::class)->handle(inbpOpen($test, $units), $test->sender);
}

it('counts the batches still to receive or turn down, not the closed ones', function (): void {
    expect(InboundBatchResource::awaitingCount())->toBe(0);

    inbpOpen($this, [inbpUnit($this)]);
    inbpSent($this, [inbpUnit($this)]);
    inbpOpen($this, [inbpUnit($this)])->update(['status' => BloodBatchStatus::Cancelled->value]);

    expect(InboundBatchResource::awaitingCount())->toBe(2);
});

it('shows the receiver a batch with the restricted facts of its units and its own events, and nothing of the sender\'s notes or staff (R7.4)', function (): void {
    $stored = inbpUnit($this);
    $screening = inbpUnit($this, BloodUnitStatus::Quarantined);
    $batch = inbpOpen($this, [$stored, $screening]);
    $batch->timeline()->create(['action' => 'UNITS_ADDED', 'recorded_by' => $this->sender->getKey(), 'description' => '1 unit added.', 'notes' => 'SECRET-SENDER-NOTE', 'occured_at' => now()]);

    // The page is the summary; the units and the history are tabs, each its own component.
    $page = Livewire::test(ViewInboundBatch::class, ['record' => $batch->getKey()])
        ->assertSuccessful()
        ->assertSee('Sending Blood Bank')
        ->assertSee('Waiting for screening')
        ->assertSee('History');

    $tab = ['ownerRecord' => $batch->fresh(), 'pageClass' => ViewInboundBatch::class];

    $units = Livewire::test(InboundBatchUnitsRelationManager::class, $tab)
        ->assertSee(ShortCode::of($stored->getKey()))
        ->assertSee('Still in screening')
        ->assertSee('Ready for pickup');

    $history = Livewire::test(BatchHistoryRelationManager::class, $tab)
        ->assertSee('Batch created for Receiving Blood Bank with 2 units.')
        ->assertDontSee('SECRET-SENDER-NOTE');

    $html = $page->html().$units->html().$history->html();

    // The unit's own history is the sender's: its entry naming the batch is not here, nor the sender's staff.
    expect($html)->not->toContain('Added to batch')
        ->and($html)->not->toContain($this->sender->user->name);
});

it('closes the batch to another facility: its page is not found', function (): void {
    $batch = inbpOpen($this, [inbpUnit($this)]);
    $stranger = T::facility('Third Blood Bank');
    T::staff($strangerUser = T::user(T::profile('Third', 'Clerk')), $stranger, 'STAFF');
    $this->actingAs($strangerUser, 'facility');
    Filament::setTenant($stranger);

    Livewire::test(ViewInboundBatch::class, ['record' => $batch->getKey()])->assertNotFound();
});

it('enables Receive units once a courier has the batch, and Turn units down for an administrator before that; each is disabled with the reason otherwise', function (): void {
    $open = inbpOpen($this, [inbpUnit($this)]);

    // Plain staff, an open batch: nothing to receive yet, and turning units down is not theirs.
    Livewire::test(ViewInboundBatch::class, ['record' => $open->getKey()])
        ->assertActionDisabled('receiveUnits')
        ->assertActionHidden('rejectUnits');

    $this->actingAs($this->adminUser, 'facility');

    Livewire::test(ViewInboundBatch::class, ['record' => $open->getKey()])
        ->assertActionDisabled('receiveUnits')
        ->assertActionEnabled('rejectUnits');

    $sent = app(DispatchBatchAction::class)->handle($open, $this->sender);

    Livewire::test(ViewInboundBatch::class, ['record' => $sent->getKey()])
        ->assertActionEnabled('receiveUnits')
        ->assertActionDisabled('rejectUnits')
        ->assertActionHasUrl('receiveUnits', InboundBatchResource::getUrl('receive', ['record' => $sent]));

    $again = inbpOpen($this, [inbpUnit($this)]);

    Livewire::test(ViewInboundBatch::class, ['record' => $again->getKey()])
        ->assertActionHasUrl('rejectUnits', InboundBatchResource::getUrl('turn-down', ['record' => $again]));
});

it('opens Turn units down with every unit of the batch in it, for an administrator before a courier has it, and shows no more than the receiver may read', function (): void {
    $one = inbpUnit($this);
    $labelled = T::unit($this->bank, $this->sender, BloodUnitStatus::Stored, ['external_din' => 'SECRET-DIN', 'external_serial_number' => 'SECRET-SERIAL']);
    $open = inbpOpen($this, [$one, $labelled]);
    $serials = [(string) $one->getKey(), (string) $labelled->getKey()];
    sort($serials);

    // Plain staff: not theirs.
    Livewire::test(TurnDownBatchUnits::class, ['record' => $open->getKey()])->assertForbidden();

    $this->actingAs($this->adminUser, 'facility');

    $page = Livewire::test(TurnDownBatchUnits::class, ['record' => $open->getKey()])
        ->assertSet('data.units', $serials)
        ->assertSet('saved', $serials);

    expect($page->html())->not->toContain('SECRET-DIN')->not->toContain('SECRET-SERIAL');

    // A courier has it: nothing to turn down, back to the batch with the reason.
    $sent = app(DispatchBatchAction::class)->handle($open, $this->sender);

    Livewire::test(TurnDownBatchUnits::class, ['record' => $sent->getKey()])
        ->assertNotified('Units cannot be turned down now')
        ->assertRedirect(InboundBatchResource::getUrl('view', ['record' => $sent]));
});

it('turns down the units taken out of the batch, with a reason, keeps the others, and the sender is told once', function (): void {
    $one = inbpUnit($this);
    $two = inbpUnit($this);
    $batch = inbpOpen($this, [$one, $two]);
    $this->actingAs($this->adminUser, 'facility');

    // $two stays: only $one is taken out.
    Livewire::test(TurnDownBatchUnits::class, ['record' => $batch->getKey()])
        ->fillForm(['units' => [(string) $two->getKey()], 'reason' => ''])
        ->call('submit')
        ->assertHasFormErrors(['reason' => 'required']);

    expect($one->fresh()->batch_id)->toBe($batch->getKey());

    Livewire::test(TurnDownBatchUnits::class, ['record' => $batch->getKey()])
        ->fillForm(['units' => [(string) $two->getKey()], 'reason' => 'No fridge space.'])
        ->call('submit')
        ->assertNotified('1 unit turned down')
        ->assertRedirect(InboundBatchResource::getUrl('index'));

    expect($one->fresh()->batch_id)->toBeNull()
        ->and($two->fresh()->batch_id)->toBe($batch->getKey());

    // Nothing taken out is refused: nothing would be turned down.
    Livewire::test(TurnDownBatchUnits::class, ['record' => $batch->getKey()])
        ->fillForm(['units' => [(string) $two->getKey()], 'reason' => 'None.'])
        ->call('submit')
        ->assertNotified('Nothing was turned down');
});

it('answers each scan on the receive page: a unit of the batch with the courier, or why not (R4.2.10)', function (): void {
    $one = inbpUnit($this);
    $labelled = T::unit($this->bank, $this->sender, BloodUnitStatus::Stored, ['external_din' => 'W1234 26 000001', 'external_product_code' => 'E0001V00']);
    $other = inbpUnit($this);
    $batch = inbpSent($this, [$one, $labelled]);

    $page = Livewire::test(ReceiveBatchUnits::class, ['record' => $batch->getKey()]);
    $answer = fn (string $mode, ?string $serial, ?string $din = null, ?string $product = null, array $scanned = []): array => $page->instance()->checkScan($mode, $serial, $din, $product, $scanned);

    expect($answer('serial', $one->getKey()))->toMatchArray(['ok' => true, 'unit' => ['serial' => $one->getKey(), 'short' => ShortCode::of($one->getKey()), 'type' => 'O+', 'component' => 'Whole blood', 'expires' => $one->expiration->format('M j, Y g:i A'), 'waiting' => false]])
        ->and($answer('label', null, 'W1234 26 000001', 'E0001V00')['unit']['serial'])->toBe($labelled->getKey())
        ->and($answer('serial', $one->getKey(), scanned: [$one->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        // Another unit, one of another batch, and a number that does not exist read the same: not in this batch.
        ->and($answer('serial', $other->getKey()))->toBe(['ok' => false, 'reason' => 'Not in this batch.'])
        ->and($answer('label', null, 'W1234 26 000001', null))->toBe(['ok' => false, 'reason' => 'Not in this batch.'])
        ->and($answer('serial', 'no-such-unit'))->toBe(['ok' => false, 'reason' => 'Not in this batch.']);
});

it('receives the scanned units from the receive page, and the unscanned stay with the courier', function (): void {
    $one = inbpUnit($this);
    $two = inbpUnit($this);
    $batch = inbpSent($this, [$one, $two]);

    Livewire::test(ReceiveBatchUnits::class, ['record' => $batch->getKey()])
        ->fillForm(['units' => [$one->getKey()], 'notes' => 'Arrived cold.'])
        ->call('submit')
        ->assertNotified('1 unit received into this facility')
        ->assertRedirect(InboundBatchResource::getUrl('view', ['record' => $batch->getKey()]));

    expect($one->fresh()->kept_by_verified_bsf)->toBe($this->peer->getKey())
        ->and($two->fresh()->status)->toBe(BloodUnitStatus::InTransit)
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::InTransit);
});

it('lists a unit already received from the batch as Received beside those still to come, and not one the sender took back (R4.2.10, R7.4)', function (): void {
    $one = inbpUnit($this);
    $two = inbpUnit($this);
    $batch = inbpSent($this, [$one, $two]);

    Livewire::test(ReceiveBatchUnits::class, ['record' => $batch->getKey()])
        ->fillForm(['units' => [$one->getKey()]])
        ->call('submit');

    $tab = ['ownerRecord' => $batch->fresh(), 'pageClass' => ViewInboundBatch::class];

    // The received unit is out of the batch but still listed, as received; the other is still with the courier.
    expect(InboundBatchUnitsRelationManager::getBadge($batch->fresh(), ViewInboundBatch::class))->toBe('2');

    Livewire::test(InboundBatchUnitsRelationManager::class, $tab)
        ->assertSee(ShortCode::of($one->getKey()))
        ->assertSee(ShortCode::of($two->getKey()))
        ->assertSee('Received')
        ->assertSee('In transit');

    // The sender cancels the rest: the unit it took back is not one this facility received.
    app(ReturnBatchAction::class)->handle($batch->fresh(), $this->sender);

    expect(InboundBatchUnitsRelationManager::getBadge($batch->fresh(), ViewInboundBatch::class))->toBe('1');

    Livewire::test(InboundBatchUnitsRelationManager::class, ['ownerRecord' => $batch->fresh(), 'pageClass' => ViewInboundBatch::class])
        ->assertSee(ShortCode::of($one->getKey()))
        ->assertDontSee(ShortCode::of($two->getKey()));
});

it('sends the receiver back to the batch when no courier has it yet, and shows nothing of a batch that is not this facility\'s', function (): void {
    $open = inbpOpen($this, [inbpUnit($this)]);

    Livewire::test(ReceiveBatchUnits::class, ['record' => $open->getKey()])
        ->assertNotified('Nothing to receive yet')
        ->assertRedirect(InboundBatchResource::getUrl('view', ['record' => $open]));

    $theirs = BloodBatch::query()->create([
        'id' => (string) Str::uuid(), 'from_verified_bsf_id' => $this->peer->getKey(), 'target_kind' => 'FACILITY',
        'destination_bsf_id' => $this->bank->bsf_id, 'status' => 'IN_TRANSIT', 'created_by' => $this->peerStaff->getKey(), 'updated_by' => $this->peerStaff->getKey(),
    ]);

    Livewire::test(ReceiveBatchUnits::class, ['record' => $theirs->getKey()])->assertNotFound();
});

it('keeps a batched unit off the receiving facility\'s Our Units, and on the sender\'s as its own (R4.2.10)', function (): void {
    $batched = inbpUnit($this);
    inbpOpen($this, [$batched]);

    // The receiving facility does not hold it: it is on Inbound batches, not on Our Units.
    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->assertCanNotSeeTableRecords([$batched]);

    // The sending facility still holds it, so it stays on All.
    $this->actingAs($this->sender->user, 'facility');
    Filament::setTenant($this->bank);

    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$batched]);
});

it('draws the batch\'s progression on its page, as the receiver reads it (R4.2.12)', function (): void {
    $batch = inbpOpen($this, [inbpUnit($this)]);

    $page = Livewire::test(ViewInboundBatch::class, ['record' => $batch->getKey()])->instance();
    $entry = collect($page->getSchema('infolist')->getFlatComponents())->first(fn ($component): bool => $component instanceof BatchProgressionEntry);

    expect($entry)->not->toBeNull()
        ->and(collect($entry->progression()->steps)->pluck('label')->all())->toBe(['Created', 'Screened', 'Handed to courier', 'Receive']);
});
