<?php

use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ManageRequestUnits;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Support\ShortCode;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R5.2, B149 — another facility's published request as a target of Create batch: the scans one after another with a
| quick answer for each, and Submit, which links the passing units to the request's slots in a batch for it. A request's page
| opens the wizard on it. This facility's own request is not here: ManageRequestUnitsTest.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->senderUser = T::user(T::profile('Clerk', 'Blood'));
    $this->sender = T::staff($this->senderUser, $this->bank, 'STAFF');
    $this->peer = T::facility('Requesting Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Requester', 'Admin')), $this->peer, 'ADMINISTRATOR');

    $this->request = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true);
    $this->wb1 = T::requestUnit($this->request, 'WHOLE_BLOOD');
    $this->wb2 = T::requestUnit($this->request, 'WHOLE_BLOOD');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->senderUser, 'facility');
    Filament::setTenant($this->bank);
});

function lkpUnit(object $test, array $overrides = [], ?BloodUnitStatus $status = null): BloodUnit
{
    return T::unit($test->bank, $test->sender, $status ?? BloodUnitStatus::Stored, $overrides);
}

function lkpWizard(object $test, $request, array $with = [])
{
    return Livewire::test(CreateBatch::class)->fillForm(['kind' => 'request', 'request_id' => $request->getKey(), 'batch' => 'new', 'units' => [], ...$with]);
}

it('offers Manage units in the header of an own request\'s Units requested tab and no button on another facility\'s or a paper request\'s, whose Create batch is on its Batches tab', function (): void {
    $units = fn ($request) => Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class]);

    $units($this->request)->assertActionHidden(TestAction::make('manageUnits')->table());

    $own = T::request($this->bank, $this->sender, 'O', 'POSITIVE', published: true);
    T::requestUnit($own, 'WHOLE_BLOOD');

    $units($own)
        ->assertActionEnabled(TestAction::make('manageUnits')->table())
        ->assertActionHasUrl(TestAction::make('manageUnits')->table(), BloodRequestResource::getUrl('manage-units', ['request' => $own->getKey()]));

    // Nothing to manage on a request that is over: shown disabled, with the reason.
    $own->update(['status' => 'CANCELLED']);

    $units($own->fresh())->assertActionDisabled(TestAction::make('manageUnits')->table());

    $paper = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true, forUnverifiedFacility: T::unverifiedFacility());
    T::requestUnit($paper, 'WHOLE_BLOOD');

    $units($paper)->assertActionHidden(TestAction::make('manageUnits')->table());
});

it('answers each scan at once, counting the slots the scans before it have taken (R4.2.10, R5.2)', function (): void {
    $one = lkpUnit($this);
    $two = lkpUnit($this);
    $three = lkpUnit($this);
    $wrong = lkpUnit($this, ['type' => 'A']);
    $screening = lkpUnit($this, status: BloodUnitStatus::Quarantined);
    $theirs = T::unit($this->peer, $this->peerAdmin, BloodUnitStatus::Stored);

    $page = lkpWizard($this, $this->request);
    $answer = fn (string $serial, array $scanned = []): array => $page->instance()->checkScan('serial', $serial, null, null, $scanned);

    expect($answer($one->getKey()))->toMatchArray(['ok' => true, 'unit' => ['serial' => $one->getKey(), 'short' => ShortCode::of($one->getKey()), 'type' => 'O+', 'component' => 'Whole blood', 'expires' => $one->expiration->format('M j, Y g:i A'), 'waiting' => false, 'external' => '', 'din' => '', 'product' => '', 'url' => BloodUnitResource::getUrl('view', ['record' => $one->getKey()])]])
        ->and($answer($two->getKey(), [$one->getKey()])['ok'])->toBeTrue()
        // Two whole-blood slots, two already scanned.
        ->and($answer($three->getKey(), [$one->getKey(), $two->getKey()]))->toBe(['ok' => false, 'reason' => 'The request has no open slot for this component.'])
        ->and($answer($one->getKey(), [$one->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        ->and($answer($wrong->getKey()))->toBe(['ok' => false, 'reason' => 'Not the request\'s blood type.'])
        ->and($answer($screening->getKey()))->toBe(['ok' => false, 'reason' => 'Still in screening: it can be linked to a request once it is stored.'])
        ->and($answer($theirs->getKey()))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.']);
});

it('links the scanned units to another facility\'s request in a batch, and opens the batch (R4.2.10)', function (): void {
    $one = lkpUnit($this);

    $page = lkpWizard($this, $this->request, ['units' => [$one->getKey()], 'notes' => 'For the ward.'])
        ->call('submit')
        ->assertNotified();

    $batch = BloodBatch::query()->sole();

    $page->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

    expect($batch->request_id)->toBe($this->request->getKey())
        ->and($batch->status)->toBe(BloodBatchStatus::Open)
        ->and($one->fresh()->request_unit_id)->toBe($this->wb1->getKey())
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);
});

it('refuses this facility\'s own request: its units go straight onto its slots, on its own page (R4.2.10)', function (): void {
    $own = T::request($this->bank, $this->sender, 'O', 'POSITIVE', published: true);
    T::requestUnit($own, 'WHOLE_BLOOD');
    $unit = lkpUnit($this);

    lkpWizard($this, $own, ['units' => [$unit->getKey()]])
        ->call('submit')
        ->assertHasFormErrors(['request_id']);

    expect(BloodBatch::query()->count())->toBe(0)->and($unit->fresh()->request_unit_id)->toBeNull();
});

it('says why when nothing could be linked, and links nothing', function (): void {
    $expired = lkpUnit($this, ['expiration' => now()->subDay()]);

    lkpWizard($this, $this->request, ['units' => [$expired->getKey()]])
        ->call('submit')
        ->assertNotified('Nothing was linked')
        ->assertNoRedirect();

    expect(BloodBatch::query()->count())->toBe(0)
        ->and($expired->fresh()->request_unit_id)->toBeNull();
});

it('offers other facilities\' published requests only, never this facility\'s own (R4.2.10)', function (): void {
    $own = T::request($this->bank, $this->sender, 'O', 'POSITIVE', published: true);
    T::requestUnit($own, 'WHOLE_BLOOD');

    $page = Livewire::test(CreateBatch::class);

    expect(collect($page->instance()->openRequests('network')['cards'])->pluck('id')->all())->toBe([$this->request->getKey()])
        ->and($page->instance()->openRequests('ours'))->toBe(['cards' => [], 'total' => 0]);
});

it('starts on the request from its page, and sends staff back when it cannot take units or is another facility\'s unpublished one (R4.2.10)', function (): void {
    Livewire::withQueryParams(['request' => $this->request->getKey()])->test(CreateBatch::class)
        ->assertSet('data.kind', 'request')
        ->assertSet('data.request_id', $this->request->getKey())
        ->assertSet('startOnUnits', true);

    $full = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true);
    // No open slot at all.

    Livewire::withQueryParams(['request' => $full->getKey()])->test(CreateBatch::class)
        ->assertNotified('Units cannot be linked now')
        ->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $full]));

    $private = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE');
    T::requestUnit($private, 'WHOLE_BLOOD');

    Livewire::withQueryParams(['request' => $private->getKey()])->test(CreateBatch::class)->assertNotFound();

    // This facility's own request has its own wizard.
    $own = T::request($this->bank, $this->sender, 'O', 'POSITIVE', published: true);
    T::requestUnit($own, 'WHOLE_BLOOD');

    Livewire::withQueryParams(['request' => $own->getKey()])->test(CreateBatch::class)
        ->assertRedirect(ManageRequestUnits::getUrl(['request' => $own->getKey()]));
});

it('shows another facility\'s request on the Review step by its facility, never by its patient (R4.2.10, R7.4)', function (): void {
    $unit = lkpUnit($this);

    lkpWizard($this, $this->request, ['units' => [$unit->getKey()]])
        ->assertSee('New Batch')
        ->assertSee($this->peer->full_name)
        ->assertSee(ShortCode::of($this->request->getKey()))
        ->assertDontSee('Requested Patient');
});
