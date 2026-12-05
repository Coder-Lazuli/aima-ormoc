<?php

use App\Actions\LinkUnitsToRequestAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\RequestBatchesRelationManager;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodUnit;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R5.2, R7.4, B156 — the batches made for a request, as a tab of its page: on this facility's own request the ones
| other facilities set aside for it, on another facility's the ones this facility sends for it, and never another sender's.
| The slot list leads each unit to its batch for the facility that sends or receives it.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->owner = T::facility('Requesting Blood Bank');
    $this->ownerUser = T::user(T::profile('Requester', 'Clerk'));
    $this->ownerStaff = T::staff($this->ownerUser, $this->owner, 'ADMINISTRATOR');

    $this->senderA = T::facility('Sending Blood Bank A');
    $this->userA = T::user(T::profile('Sender', 'A'));
    $this->staffA = T::staff($this->userA, $this->senderA, 'ADMINISTRATOR');

    $this->senderB = T::facility('Sending Blood Bank B');
    $this->userB = T::user(T::profile('Sender', 'B'));
    $this->staffB = T::staff($this->userB, $this->senderB, 'ADMINISTRATOR');

    $this->request = T::request($this->owner, $this->ownerStaff, 'O', 'POSITIVE', published: true);
    T::requestUnit($this->request, 'WHOLE_BLOOD');
    T::requestUnit($this->request, 'WHOLE_BLOOD');
    T::requestUnit($this->request, 'WHOLE_BLOOD');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
});

function rbActAs(object $test, string $who): void
{
    [$user, $facility] = match ($who) {
        'owner' => [$test->ownerUser, $test->owner],
        'a' => [$test->userA, $test->senderA],
        default => [$test->userB, $test->senderB],
    };

    $test->actingAs($user, 'facility');
    Filament::setTenant($facility);
}

/** A stored unit of the facility, linked to the request by its staff: a batch for the request, or straight on its slot. */
function rbSend(object $test, string $facility, string $staff): array
{
    $unit = T::unit($test->{$facility}, $test->{$staff}, BloodUnitStatus::Stored);
    $result = app(LinkUnitsToRequestAction::class)->handle($test->{$staff}, $test->request, [(string) $unit->getKey()]);

    return [$unit->fresh(), $result['batch']];
}

function rbTab(object $test)
{
    return Livewire::test(RequestBatchesRelationManager::class, ['ownerRecord' => $test->request, 'pageClass' => ViewBloodRequest::class]);
}

it('lists on an own request the batches other facilities made for it, with who sent each, and none made for another request (R4.2.10)', function (): void {
    [, $batchA] = rbSend($this, 'senderA', 'staffA');
    [, $batchB] = rbSend($this, 'senderB', 'staffB');

    $elsewhere = T::request($this->owner, $this->ownerStaff, 'A', 'POSITIVE', published: true);
    T::requestUnit($elsewhere, 'WHOLE_BLOOD');
    $unit = T::unit($this->senderA, $this->staffA, BloodUnitStatus::Stored, ['type' => 'A']);
    $other = app(LinkUnitsToRequestAction::class)->handle($this->staffA, $elsewhere, [(string) $unit->getKey()])['batch'];

    rbActAs($this, 'owner');

    expect(RequestBatchesRelationManager::getTitle($this->request, ViewBloodRequest::class))->toBe('Inbound batches')
        ->and(RequestBatchesRelationManager::getBadge($this->request, ViewBloodRequest::class))->toBe('2');

    rbTab($this)
        ->assertCanSeeTableRecords([$batchA, $batchB])
        ->assertCanNotSeeTableRecords([$other])
        ->assertTableColumnVisible('from')
        ->assertTableColumnStateSet('from', 'Sending Blood Bank A', $batchA)
        ->assertActionHidden(TestAction::make('createBatch')->table());
});

it('lists on another facility\'s request only this facility\'s own batches for it, never another sender\'s, and offers Create batch (R4.2.10, R7.4)', function (): void {
    [, $batchA] = rbSend($this, 'senderA', 'staffA');
    [, $batchB] = rbSend($this, 'senderB', 'staffB');

    rbActAs($this, 'a');

    expect(RequestBatchesRelationManager::getTitle($this->request, ViewBloodRequest::class))->toBe('Our batches')
        ->and(RequestBatchesRelationManager::getBadge($this->request, ViewBloodRequest::class))->toBe('1');

    rbTab($this)
        ->assertCanSeeTableRecords([$batchA])
        ->assertCanNotSeeTableRecords([$batchB])
        ->assertTableColumnHidden('from')
        ->assertActionVisible(TestAction::make('createBatch')->table())
        ->assertActionEnabled(TestAction::make('createBatch')->table())
        ->assertActionHasUrl(TestAction::make('createBatch')->table(), BatchResource::getUrl('create', ['request' => $this->request->getKey()]));
});

it('opens a row on the batch\'s page on the viewer\'s side: the sender\'s, or the receiver\'s (R4.2.10)', function (): void {
    [, $batchA] = rbSend($this, 'senderA', 'staffA');

    rbActAs($this, 'a');
    expect(rbTab($this)->instance()->getTable()->getRecordUrl($batchA))->toBe(OutboundBatchResource::getUrl('view', ['record' => $batchA]));

    rbActAs($this, 'owner');
    expect(rbTab($this)->instance()->getTable()->getRecordUrl($batchA))->toBe(InboundBatchResource::getUrl('view', ['record' => $batchA]));
});

it('leads a slot\'s unit to its batch for the facility that sends or receives it, and for nobody else (R4.2.10, R7.4)', function (): void {
    [$sent, $batchA] = rbSend($this, 'senderA', 'staffA');
    $slotA = $sent->requestUnit;

    // This facility's own unit goes straight on a slot, with no batch.
    $own = T::unit($this->owner, $this->ownerStaff, BloodUnitStatus::Stored);
    app(LinkUnitsToRequestAction::class)->handle($this->ownerStaff, $this->request, [(string) $own->getKey()]);
    $slotOwn = BloodUnit::query()->find($own->getKey())->requestUnit;

    $tab = fn () => Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $this->request, 'pageClass' => ViewBloodRequest::class]);

    rbActAs($this, 'owner');
    $tab()
        ->assertTableColumnStateSet('batch', $batchA->reference(), $slotA)
        ->assertTableColumnStateSet('batch', null, $slotOwn);

    rbActAs($this, 'a');
    $tab()->assertTableColumnStateSet('batch', $batchA->reference(), $slotA);

    // Another sender is neither the sender nor the receiver of that batch.
    rbActAs($this, 'b');
    $tab()->assertTableColumnStateSet('batch', null, $slotA);
});
