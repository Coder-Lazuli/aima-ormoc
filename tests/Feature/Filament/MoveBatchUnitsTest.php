<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\LinkUnitsToRequestAction;
use App\Actions\MoveBatchUnitsAction;
use App\Actions\ReservePaperRequestBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\MoveBatchUnits;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\Notification;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R5.2, B149 — Move units: from an open batch to any other open batch of the sender, or to a new one for any target, in
| one step and all or nothing. A request's slots follow the units (the old slot reopens, the new one is taken), the old target is
| told its units are withdrawn and the new one that they are coming. A paper request's batch is moved out of, never into.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'ADMINISTRATOR');

    $this->peer = T::facility('Receiving Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'ADMINISTRATOR');
    $this->other = T::facility('Other Blood Bank');
    $this->otherAdmin = T::staff(T::user(T::profile('Other', 'Admin')), $this->other, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

function mvUnit(object $test, string $component = 'WHOLE_BLOOD', array $overrides = []): BloodUnit
{
    return T::unit($test->bank, $test->staff, BloodUnitStatus::Stored, $overrides, $component);
}

function mvSerials(array $units): array
{
    return array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units);
}

/** A batch of the sender's stock for a facility. */
function mvStock(object $test, array $units, $facility = null): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->staff, ($facility ?? $test->peer)->bsf_id, mvSerials($units))['batch'];
}

/** A published request of a facility, with a slot for each component, and a batch of the sender's units for it. */
function mvRequest(object $test, array $components = ['WHOLE_BLOOD'], $facility = null, $admin = null): BloodRequest
{
    $request = T::request($facility ?? $test->peer, $admin ?? $test->peerAdmin, 'O', 'POSITIVE', published: true);

    foreach ($components as $component) {
        T::requestUnit($request, $component);
    }

    return $request;
}

function mvRequestBatch(object $test, BloodRequest $request, array $units): BloodBatch
{
    return app(LinkUnitsToRequestAction::class)->handle($test->staff, $request, mvSerials($units))['batch'];
}

function mvMove(BloodBatch $from, array $units, ?BloodBatch $to, ?array $target, object $test): array
{
    return app(MoveBatchUnitsAction::class)->handle($from, mvSerials($units), $to, $target, $test->staff);
}

function mvNotices(string $code): int
{
    return Notification::query()->whereHas('type', fn ($type) => $type->where('code', $code))->count();
}

it('moves units from a request\'s batch to a stock batch: the slot reopens, the requester is told they are withdrawn and the other facility that they are coming (R4.2.10, R5.2)', function (): void {
    $request = mvRequest($this);
    $unit = mvUnit($this);
    $from = mvRequestBatch($this, $request, [$unit]);
    $slot = $unit->fresh()->requestUnit;
    $stock = mvStock($this, [mvUnit($this)], $this->other);
    $withdrawn = mvNotices('INCOMING_UNIT_WITHDRAWN');
    $coming = mvNotices('INCOMING_UNIT_RESERVED');

    $result = mvMove($from, [$unit], $stock, null, $this);

    expect($unit->fresh()->batch_id)->toBe($stock->getKey())
        ->and($unit->fresh()->request_unit_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($from->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($result['to']->getKey())->toBe($stock->getKey())
        ->and(mvNotices('INCOMING_UNIT_WITHDRAWN'))->toBe($withdrawn + 1)
        ->and(mvNotices('INCOMING_UNIT_RESERVED'))->toBeGreaterThan($coming);
});

it('moves units from a stock batch to another facility\'s request, in a batch for it, taking its slot (R4.2.10, R5.2)', function (): void {
    $unit = mvUnit($this);
    $from = mvStock($this, [$unit, mvUnit($this)]);
    $request = mvRequest($this, ['WHOLE_BLOOD'], $this->other, $this->otherAdmin);

    $result = mvMove($from, [$unit], null, ['kind' => 'request', 'request' => $request], $this);

    $batch = $result['to'];

    expect($batch->target_kind)->toBe(BloodBatchTarget::Request)
        ->and((string) $batch->request_id)->toBe((string) $request->getKey())
        ->and($unit->fresh()->batch_id)->toBe($batch->getKey())
        ->and($unit->fresh()->request_unit_id)->not->toBeNull()
        ->and($from->fresh()->status)->toBe(BloodBatchStatus::Open);
});

it('moves units between two requests: the first slot reopens and the second is taken (R4.2.10, R5.2)', function (): void {
    $first = mvRequest($this);
    $second = mvRequest($this, ['WHOLE_BLOOD', 'WHOLE_BLOOD'], $this->other, $this->otherAdmin);
    $unit = mvUnit($this);
    $from = mvRequestBatch($this, $first, [$unit]);
    $slot = $unit->fresh()->requestUnit;
    $intoSecond = mvRequestBatch($this, $second, [mvUnit($this)]);

    mvMove($from, [$unit], $intoSecond, null, $this);

    expect($unit->fresh()->batch_id)->toBe($intoSecond->getKey())
        ->and($unit->fresh()->requestUnit->blood_request_id)->toBe($second->getKey())
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($from->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

it('moves units to another batch for the same request, which keeps the request\'s slots filled (R4.2.10)', function (): void {
    $request = mvRequest($this, ['WHOLE_BLOOD', 'WHOLE_BLOOD']);
    $one = mvUnit($this);
    $two = mvUnit($this);
    $from = mvRequestBatch($this, $request, [$one, $two]);

    $result = mvMove($from, [$two], null, ['kind' => 'request', 'request' => $request], $this);

    expect($two->fresh()->batch_id)->toBe($result['to']->getKey())
        ->and($two->fresh()->request_unit_id)->not->toBeNull()
        ->and($one->fresh()->batch_id)->toBe($from->getKey())
        ->and($request->units()->where('status', RequestUnitStatus::Pending->value)->count())->toBe(0);
});

it('moves nothing when a unit is refused on the other side, and the units stay where they were (R4.2.10)', function (): void {
    $request = mvRequest($this);
    $wrongType = mvUnit($this, 'WHOLE_BLOOD', ['type' => 'A']);
    $from = mvStock($this, [$wrongType, mvUnit($this)]);
    $notices = Notification::query()->count();

    expect(fn () => mvMove($from, [$wrongType], null, ['kind' => 'request', 'request' => $request], $this))
        ->toThrow(ValidationException::class);

    expect($wrongType->fresh()->batch_id)->toBe($from->getKey())
        ->and(BloodBatch::query()->count())->toBe(1)
        ->and(Notification::query()->count())->toBe($notices);
});

it('refuses a batch a courier has, a stale version, this facility\'s own request and a paper request\'s batch as a destination (R4.2.10)', function (): void {
    $unit = mvUnit($this);
    $from = mvStock($this, [$unit, mvUnit($this)]);
    $to = mvStock($this, [mvUnit($this)], $this->other);

    // A stale version: someone changed the batch after the page read it.
    expect(fn () => app(MoveBatchUnitsAction::class)->handle($from, mvSerials([$unit]), $to, null, $this->staff, (int) $from->version - 1))->toThrow(ValidationException::class);

    // This facility's own request takes units straight onto its slots, never in a batch.
    $own = T::request($this->bank, $this->staff, 'O', 'POSITIVE', published: true);
    T::requestUnit($own, 'WHOLE_BLOOD');

    expect(fn () => mvMove($from, [$unit], null, ['kind' => 'request', 'request' => $own], $this))->toThrow(ValidationException::class);

    // A paper request's batch is made with the request and cannot be moved into.
    $paper = app(ReservePaperRequestBatchAction::class)->handle($this->staff, T::unverifiedFacility()->bsf_id, ['physician' => 'Dr. Reyes', 'patient_name' => 'Maria Santos', 'paper_blood_group' => 'O+'], mvSerials([mvUnit($this)]))['batch'];

    expect(fn () => mvMove($from, [$unit], $paper, null, $this))->toThrow(ValidationException::class);

    // A courier has it: nothing moves out of it.
    $moving = app(DispatchBatchAction::class)->handle(mvStock($this, [mvUnit($this)]), $this->staff);

    expect(fn () => mvMove($moving, [$moving->units()->first()], null, ['kind' => 'facility', 'destination_bsf_id' => $this->peer->bsf_id], $this))->toThrow(ValidationException::class);

    expect($unit->fresh()->batch_id)->toBe($from->getKey());
});

it('moves units out of a paper request\'s batch, or to a new paper request, with its slots following (R4.2.10, R5.2)', function (): void {
    $unit = mvUnit($this);
    $other = mvUnit($this);
    $from = app(ReservePaperRequestBatchAction::class)->handle($this->staff, T::unverifiedFacility()->bsf_id, ['physician' => 'Dr. Reyes', 'patient_name' => 'Maria Santos', 'paper_blood_group' => 'O+'], mvSerials([$unit, $other]))['batch'];

    $result = mvMove($from, [$unit], null, ['kind' => 'facility', 'destination_bsf_id' => $this->peer->bsf_id], $this);

    expect($unit->fresh()->batch_id)->toBe($result['to']->getKey())
        ->and($unit->fresh()->request_unit_id)->toBeNull()
        ->and($result['to']->target_kind)->toBe(BloodBatchTarget::Facility);

    $new = mvMove($from->fresh(), [$other], null, [
        'kind' => 'paper',
        'paper_facility_id' => T::unverifiedFacility('Second Station')->bsf_id,
        'patient' => ['physician' => 'Dr. Cruz', 'patient_name' => 'Jose Rizal', 'paper_blood_group' => 'O+'],
    ], $this);

    expect(BloodRequest::query()->whereNotNull('from_unverified_bsf_id')->count())->toBe(2)
        ->and($other->fresh()->batch_id)->toBe($new['to']->getKey())
        ->and($from->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

it('takes the units on the page, then where they go (a batch, or a new one that asks what it is for), and moves them on submit (R4.2.10)', function (): void {
    $one = mvUnit($this);
    $two = mvUnit($this);
    $from = mvStock($this, [$one, $two]);
    $to = mvStock($this, [mvUnit($this)], $this->other);

    $serials = mvSerials([$one, $two]);
    sort($serials);

    $page = Livewire::withQueryParams(['batch' => $from->getKey()])->test(MoveBatchUnits::class)
        ->assertSet('data.units', [])
        ->assertSet('saved', $serials)
        // New Batch, the first choice, is chosen to begin with.
        ->assertSet('data.destination', 'new')
        ->assertSee($to->reference());

    // The batch's own units are listed to choose from, leaving out the ones already chosen.
    expect(array_column($page->instance()->openUnits()['cards'], 'serial'))->toEqualCanonicalizing($serials)
        ->and(array_column($page->instance()->openUnits(added: [(string) $one->getKey()])['cards'], 'serial'))->toBe([(string) $two->getKey()]);

    // Move one to the other open batch.
    $page->fillForm(['units' => [(string) $one->getKey()], 'destination' => $to->getKey(), 'kind' => 'facility'])
        ->call('submit')
        ->assertNotified('1 unit moved to batch '.$to->reference())
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $from]));

    expect($one->fresh()->batch_id)->toBe($to->getKey());

    // The other to a new batch for a facility chosen on the page.
    Livewire::withQueryParams(['batch' => $from->getKey()])->test(MoveBatchUnits::class)
        ->fillForm(['units' => [(string) $two->getKey()], 'destination' => 'new', 'kind' => 'facility', 'destination_bsf_id' => $this->peer->bsf_id])
        ->call('submit')
        ->assertNotified();

    expect($two->fresh()->batch_id)->not->toBe($from->getKey())
        ->and($from->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

it("takes a scanned unit only when it is one of the batch's, by serial number or by DIN and product code, and refuses any other (R4.2.10, R7.4)", function (): void {
    $labelled = mvUnit($this, 'WHOLE_BLOOD', ['external_din' => 'W1234 26 000001', 'external_product_code' => 'E0001V00']);
    $one = mvUnit($this);
    $from = mvStock($this, [$labelled, $one]);
    $elsewhere = mvUnit($this);
    mvStock($this, [$elsewhere], $this->other);
    $unbatched = mvUnit($this);

    $page = Livewire::withQueryParams(['batch' => $from->getKey()])->test(MoveBatchUnits::class);
    $ask = fn (string $mode, ?string $serial, ?string $din = null, ?string $product = null, array $scanned = []): array => $page->instance()->checkScan($mode, $serial, $din, $product, $scanned);

    expect($ask('serial', $one->getKey())['ok'])->toBeTrue()
        ->and($ask('label', null, 'W1234 26 000001', 'E0001V00')['unit']['serial'])->toBe($labelled->getKey())
        ->and($ask('serial', $one->getKey(), scanned: [$one->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        // Another batch's unit, a unit in no batch and a number that does not exist read the same.
        ->and($ask('serial', $elsewhere->getKey()))->toBe(['ok' => false, 'reason' => 'Not in this batch.'])
        ->and($ask('serial', $unbatched->getKey()))->toBe(['ok' => false, 'reason' => 'Not in this batch.'])
        ->and($ask('serial', 'no-such-unit'))->toBe(['ok' => false, 'reason' => 'Not in this batch.']);
});

it("greys out the units the destination would refuse, with the reason, and refuses their scan; a facility's stock refuses none (R4.2.10, R5.2)", function (): void {
    $fits = mvUnit($this);
    $wrongType = mvUnit($this, 'WHOLE_BLOOD', ['type' => 'A']);
    $platelets = mvUnit($this, 'PLATELETS');
    $screening = T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined);
    $from = mvStock($this, [$fits, $wrongType, $platelets, $screening]);
    $request = mvRequest($this, ['WHOLE_BLOOD'], $this->other, $this->otherAdmin);

    $blocked = fn ($page): array => collect($page->instance()->openUnits()['cards'])->mapWithKeys(fn (array $card): array => [$card['serial'] => $card['blocked']])->all();

    // The destination is chosen first: a Network Request that needs O+ whole blood.
    $page = Livewire::withQueryParams(['batch' => $from->getKey()])->test(MoveBatchUnits::class)
        ->fillForm(['units' => [], 'destination' => 'new', 'kind' => 'request', 'request_id' => $request->getKey()]);

    expect($blocked($page))->toMatchArray([
        (string) $fits->getKey() => null,
        (string) $wrongType->getKey() => 'Not the request\'s blood type.',
        (string) $platelets->getKey() => 'The request has no open slot for this component.',
        (string) $screening->getKey() => 'Still in screening: it can be linked to a request once it is stored.',
    ]);

    // A refused unit cannot be scanned either.
    expect($page->instance()->checkScan('serial', (string) $wrongType->getKey(), null, null, []))->toBe(['ok' => false, 'reason' => 'Not the request\'s blood type.'])
        ->and($page->instance()->checkScan('serial', (string) $fits->getKey(), null, null, [])['ok'])->toBeTrue();

    // A paper request asks for the blood type named.
    $page->fillForm(['units' => [], 'destination' => 'new', 'kind' => 'paper', 'paper_blood_group' => 'A+']);

    expect($blocked($page)[(string) $fits->getKey()])->toBe('Not the blood type the request asks for (A+).');

    // Another facility's stock takes any unit.
    $page->fillForm(['units' => [], 'destination' => 'new', 'kind' => 'facility']);

    expect(array_filter($blocked($page)))->toBe([]);
});

it("counts the slots this batch's own units free when they go back to the same request (R4.2.10, R5.2)", function (): void {
    $request = mvRequest($this, ['WHOLE_BLOOD', 'WHOLE_BLOOD']);
    $one = mvUnit($this);
    $two = mvUnit($this);
    $from = mvRequestBatch($this, $request, [$one, $two]);

    // The request has no open slot left, but the units hold two of its own: another batch for it takes them.
    $page = Livewire::withQueryParams(['batch' => $from->getKey()])->test(MoveBatchUnits::class)
        ->fillForm(['units' => [], 'destination' => 'new', 'kind' => 'request', 'request_id' => $request->getKey()]);

    expect(collect($page->instance()->openUnits()['cards'])->pluck('blocked')->filter()->all())->toBe([]);
});

it('is not offered a batch a courier has, another facility\'s batch is not found, and a new batch asks for what it is for (R4.2.10, R7.4)', function (): void {
    $moving = app(DispatchBatchAction::class)->handle(mvStock($this, [mvUnit($this)]), $this->staff);

    Livewire::withQueryParams(['batch' => $moving->getKey()])->test(MoveBatchUnits::class)
        ->assertNotified('Units cannot be moved now')
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $moving]));

    Livewire::withQueryParams(['batch' => 'no-such-batch'])->test(MoveBatchUnits::class)->assertNotFound();

    // The batch it is in is not a place to move to: the choice must be another batch, or a new one.
    $current = mvStock($this, [mvUnit($this), mvUnit($this)]);

    Livewire::withQueryParams(['batch' => $current->getKey()])->test(MoveBatchUnits::class)
        ->fillForm(['units' => [(string) $current->units()->first()->getKey()], 'destination' => $current->getKey(), 'kind' => 'facility'])
        ->call('submit')
        ->assertHasFormErrors(['destination']);

    // A new batch for a facility needs the facility.
    $from = mvStock($this, [mvUnit($this), mvUnit($this)]);

    Livewire::withQueryParams(['batch' => $from->getKey()])->test(MoveBatchUnits::class)
        ->fillForm(['units' => [], 'destination' => 'new', 'kind' => 'facility'])
        ->call('submit')
        ->assertHasFormErrors(['destination_bsf_id' => 'required']);
});
