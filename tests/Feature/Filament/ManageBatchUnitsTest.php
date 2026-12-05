<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\LinkUnitsToRequestAction;
use App\Actions\ReservePaperRequestBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\Batches\Pages\ManageBatchUnits;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\Pages\ViewOutboundBatch;
use App\Filament\Facility\Resources\OutboundBatches\RelationManagers\BatchUnitsRelationManager;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 — Manage units on a batch this facility sends: the batch's units are chosen when it opens, units can be taken
| out and others added, and Submit applies both at once with one reason for the units taken out. A paper request's batch can
| only have units taken out. A batch a courier has, or another facility's, cannot be managed.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->peerStaff = T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

function mbUnit(object $test, string $component = 'WHOLE_BLOOD', array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides, $component);
}

function mbBatch(object $test, array $units): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->staff, $test->peer->bsf_id, collect($units)->map->getKey()->all())['batch'];
}

function mbPage(BloodBatch $batch)
{
    return Livewire::withQueryParams(['batch' => $batch->getKey()])->test(ManageBatchUnits::class);
}

function mbSerials(array $units): array
{
    return array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units);
}

it('opens with the batch\'s units chosen, and refuses a batch a courier has, another facility\'s and one that does not exist (R4.2.10, R7.4)', function (): void {
    $one = mbUnit($this);
    $two = mbUnit($this);
    $batch = mbBatch($this, [$one, $two]);

    $sorted = mbSerials([$one, $two]);
    sort($sorted);

    mbPage($batch)->assertSet('data.units', $sorted)->assertSet('saved', $sorted);

    // A courier has it: not changeable, back to the batch with the reason.
    $moving = app(DispatchBatchAction::class)->handle(mbBatch($this, [mbUnit($this)]), $this->staff);

    mbPage($moving)
        ->assertNotified('Units cannot be changed now')
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $moving]));

    // Another facility's batch is never found.
    $theirs = BloodBatch::query()->create([
        'id' => (string) Str::uuid(), 'from_verified_bsf_id' => $this->peer->getKey(), 'target_kind' => 'FACILITY',
        'destination_bsf_id' => $this->bank->bsf_id, 'status' => BloodBatchStatus::Open->value,
        'created_by' => $this->peerStaff->getKey(), 'updated_by' => $this->peerStaff->getKey(),
    ]);

    mbPage($theirs)->assertNotFound();
    Livewire::withQueryParams(['batch' => 'no-such-batch'])->test(ManageBatchUnits::class)->assertNotFound();
});

it('takes units out and adds others in one submit, with one reason, and tells the facility (R4.2.10)', function (): void {
    $keep = mbUnit($this);
    $out = mbUnit($this);
    $new = mbUnit($this);
    $batch = mbBatch($this, [$keep, $out]);

    mbPage($batch)
        ->fillForm(['units' => mbSerials([$keep, $new]), 'reason' => 'Needed here.'])
        ->call('submit')
        ->assertNotified()
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

    expect($out->fresh()->batch_id)->toBeNull()
        ->and($new->fresh()->batch_id)->toBe($batch->getKey())
        ->and($keep->fresh()->batch_id)->toBe($batch->getKey())
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Open);
});

it('shows the batch by its full id and what changes on the Review step (R4.2.10)', function (): void {
    $keep = mbUnit($this);
    $out = mbUnit($this);
    $new = mbUnit($this);
    $batch = mbBatch($this, [$keep, $out]);

    mbPage($batch)
        ->fillForm(['units' => mbSerials([$keep, $new])])
        ->assertSee('Batch: '.$batch->getKey())
        ->assertSee('Receiving Blood Bank')
        ->assertSee('Adding')
        ->assertSee('Taking out')
        ->assertSee('Staying');
});

it('asks why when units are taken out, and says nothing was changed when nothing was (R4.2.10)', function (): void {
    $keep = mbUnit($this);
    $out = mbUnit($this);
    $batch = mbBatch($this, [$keep, $out]);

    mbPage($batch)
        ->fillForm(['units' => mbSerials([$keep]), 'reason' => ''])
        ->call('submit')
        ->assertHasFormErrors(['reason' => 'required']);

    expect($out->fresh()->batch_id)->toBe($batch->getKey());

    mbPage($batch)->call('submit')->assertNotified('Nothing was changed');
});

it('cancels the batch when every unit is taken out, and adds before it does so a swap keeps it (R4.2.10)', function (): void {
    $one = mbUnit($this);
    $two = mbUnit($this);
    $batch = mbBatch($this, [$one]);

    // Every unit swapped for another: the batch is not cancelled in between.
    mbPage($batch)->fillForm(['units' => mbSerials([$two]), 'reason' => 'Swapped.'])->call('submit')->assertNotified();

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and($two->fresh()->batch_id)->toBe($batch->getKey())
        ->and($one->fresh()->batch_id)->toBeNull();

    mbPage($batch)->fillForm(['units' => [], 'reason' => 'Not needed.'])->call('submit')->assertNotified();

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

it('changes nothing when one part of the change is refused, and when someone else changed the batch meanwhile (R4.2.10)', function (): void {
    $keep = mbUnit($this);
    $out = mbUnit($this);
    $expired = mbUnit($this, overrides: ['expiration' => now()->subDay()]);
    $batch = mbBatch($this, [$keep, $out]);

    // Nothing the page adds can go in: the whole change, the removal too, is not made.
    mbPage($batch)->fillForm(['units' => mbSerials([$keep, $expired]), 'reason' => 'Swap.'])->call('submit')->assertNotified('Nothing was changed');

    expect($out->fresh()->batch_id)->toBe($batch->getKey())
        ->and($expired->fresh()->batch_id)->toBeNull();

    // Someone else adds a unit after the page was opened: its version is old.
    $page = mbPage($batch);
    app(AddUnitsToBatchAction::class)->handle($this->staff, $this->peer->bsf_id, [(string) mbUnit($this)->getKey()], $batch);

    $page->fillForm(['units' => mbSerials([$keep]), 'reason' => 'Late.'])->call('submit')->assertNotified('Nothing was changed');

    expect($out->fresh()->batch_id)->toBe($batch->getKey());
});

it('lists the stored units to add, never one already in a batch, and answers each scan by the same rules (R4.2.7)', function (): void {
    $inBatch = mbUnit($this);
    $free = mbUnit($this);
    $screening = mbUnit($this, status: BloodUnitStatus::Quarantined);
    $theirs = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);
    $batch = mbBatch($this, [$inBatch]);

    $page = mbPage($batch);
    $ask = fn (string $serial, array $scanned = []): array => $page->instance()->checkScan('serial', $serial, null, null, $scanned);

    expect(array_column($page->instance()->openUnits()['cards'], 'serial'))->toBe([$free->getKey()])
        ->and($ask($free->getKey())['ok'])->toBeTrue()
        // A unit the batch has, taken out and scanned again, is put back.
        ->and($ask($inBatch->getKey())['ok'])->toBeTrue()
        ->and($ask($screening->getKey())['ok'])->toBeTrue()
        ->and($ask($free->getKey(), [$free->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        ->and($ask($theirs->getKey()))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.']);
});

it('adds to and takes units out of a request batch by the request\'s slots, which its own units already hold (R4.2.10, R5.2)', function (): void {
    $request = T::request($this->peer, $this->peerStaff, 'O', 'POSITIVE', published: true);
    T::requestUnit($request, 'WHOLE_BLOOD');
    T::requestUnit($request, 'WHOLE_BLOOD');
    $first = mbUnit($this);
    $second = mbUnit($this);
    $third = mbUnit($this);
    $batch = app(LinkUnitsToRequestAction::class)->handle($this->staff, $request, [$first->getKey()])['batch'];

    $page = mbPage($batch);
    $ask = fn (string $serial, array $scanned): array => $page->instance()->checkScan('serial', $serial, null, null, $scanned);

    // Two slots: the batch's unit holds one, so one more fits and a third does not.
    expect($ask($second->getKey(), [$first->getKey()])['ok'])->toBeTrue()
        ->and($ask($third->getKey(), [$first->getKey(), $second->getKey()])['reason'])->toBe('The request has no open slot for this component.');

    $page->fillForm(['units' => mbSerials([$first, $second])])->call('submit')->assertNotified();

    expect($second->fresh()->request_unit_id)->not->toBeNull()
        ->and($batch->fresh()->units()->count())->toBe(2);

    // Swapping the unit the batch had for a third: the slot it frees takes the new one.
    mbPage($batch)->fillForm(['units' => mbSerials([$second, $third]), 'reason' => 'Wrong unit.'])->call('submit')->assertNotified();

    expect($first->fresh()->batch_id)->toBeNull()
        ->and($third->fresh()->batch_id)->toBe($batch->getKey());
});

it('only takes units out of a paper request\'s batch, and offers no list to add from (R4.2.10, R5.2)', function (): void {
    $outside = T::unverifiedFacility();
    $one = mbUnit($this);
    $two = mbUnit($this);
    $extra = mbUnit($this);
    $paper = app(ReservePaperRequestBatchAction::class)->handle($this->staff, $outside->bsf_id, ['physician' => 'Dr. Reyes', 'patient_name' => 'Maria Santos', 'paper_blood_group' => 'O+'], mbSerials([$one, $two]));
    $batch = $paper['batch'];

    $page = mbPage($batch);

    expect($page->instance()->openUnits())->toBe(['cards' => [], 'total' => 0])
        ->and($page->instance()->checkScan('serial', (string) $extra->getKey(), null, null, [])['reason'])->toBe('A paper request\'s batch cannot be added to.');

    $page->fillForm(['units' => mbSerials([$one, $extra]), 'reason' => 'x'])->call('submit')->assertNotified('Nothing was changed');

    expect($extra->fresh()->batch_id)->toBeNull();

    mbPage($batch)->fillForm(['units' => mbSerials([$one]), 'reason' => 'Not needed.'])->call('submit')->assertNotified();

    expect($two->fresh()->batch_id)->toBeNull();
});

it('is where a batch\'s page leads: Manage units, disabled with the reason once a courier has it, and Move units in the menu (R4.2.10, B92)', function (): void {
    $batch = mbBatch($this, [mbUnit($this), mbUnit($this)]);

    $tab = fn (BloodBatch $of) => Livewire::test(BatchUnitsRelationManager::class, ['ownerRecord' => $of, 'pageClass' => ViewOutboundBatch::class]);

    // The two buttons are in the header of the Units tab's table, and the page itself has neither.
    Livewire::test(ViewOutboundBatch::class, ['record' => $batch->getKey()])
        ->assertActionDoesNotExist('manageUnits')
        ->assertActionDoesNotExist('moveUnits');

    $tab($batch)
        ->assertSee('Manage units')
        ->assertSee('Move units')
        ->assertActionEnabled(TestAction::make('manageUnits')->table())
        ->assertActionHasUrl(TestAction::make('manageUnits')->table(), BatchResource::getUrl('manage', ['batch' => $batch->getKey()]))
        ->assertActionEnabled(TestAction::make('moveUnits')->table())
        ->assertActionHasUrl(TestAction::make('moveUnits')->table(), BatchResource::getUrl('move', ['batch' => $batch->getKey()]));

    $moving = app(DispatchBatchAction::class)->handle($batch, $this->staff);

    $tab($moving)
        ->assertActionDisabled(TestAction::make('manageUnits')->table())
        ->assertActionDisabled(TestAction::make('moveUnits')->table());
});
