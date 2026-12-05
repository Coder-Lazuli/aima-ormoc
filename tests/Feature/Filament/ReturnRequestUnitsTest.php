<?php

use App\Actions\IssueBloodUnitAction;
use App\Actions\IssueRequestUnitsAction;
use App\Actions\ReturnRequestUnitsAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ReturnRequestUnits;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Support\ShortCode;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.6, R5.2 (drafted, B165) — Return units: the issued units of this facility's own request handed back unopened as a group, all
| or none, with one time for the record that has to suit every unit.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Other Blood Bank');
    $this->peerStaff = T::staff(T::user(T::profile('Peer', 'Admin')), $this->peer, 'ADMINISTRATOR');

    $this->request = T::request($this->bank, $this->staff, 'O', 'POSITIVE', published: true);

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

/** One of this facility's units on a slot of the request, issued now (so its window opens now). @return array{0: \App\Models\BloodRequestUnit, 1: BloodUnit} */
function returnSlotUnit(object $test, array $overrides = []): array
{
    $slot = T::requestUnit($test->request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $unit = T::unit($test->bank, $test->staff, BloodUnitStatus::Stored, [
        'request_id' => $test->request->getKey(),
        'request_unit_id' => $slot->getKey(),
        ...$overrides,
    ]);

    app(IssueBloodUnitAction::class)->handle($unit, $test->staff, emergencyCrossmatchSkip: true);

    return [$slot->fresh(), $unit->fresh()];
}

function returnPage(object $test, ?BloodRequest $request = null)
{
    return Livewire::withQueryParams(['request' => ($request ?? $test->request)->getKey()])->test(ReturnRequestUnits::class);
}

function returnUnits(object $test, array $units, ?string $stated = null, int $version = -1): void
{
    app(ReturnRequestUnitsAction::class)->handle(
        $test->request->fresh(),
        $test->staff,
        array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units),
        null,
        $stated,
        $version === -1 ? (int) $test->request->fresh()->version : $version,
    );
}

it('opens with no unit chosen and returns the units chosen together, the slots on site again and Issue units listing them (R4.2.6, R5.2)', function (): void {
    [$slotA, $a] = returnSlotUnit($this);
    [$slotB, $b] = returnSlotUnit($this);

    returnPage($this)->assertSet('data.units', [])->call('submit')->assertHasErrors(['data.units']);

    returnPage($this)
        ->fillForm(['units' => [(string) $a->getKey(), (string) $b->getKey()]])
        ->call('submit')
        ->assertNotified('2 units returned')
        ->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $this->request]));

    expect($a->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($b->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($slotA->fresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($slotB->fresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and(app(IssueRequestUnitsAction::class)->eligible($this->request, $this->staff)->pluck('serial_number')->all())
        ->toContain($a->getKey(), $b->getKey());
});

it('leaves a unit that is unticked issued (R4.2.6)', function (): void {
    [, $back] = returnSlotUnit($this);
    [, $staying] = returnSlotUnit($this);

    returnPage($this)->fillForm(['units' => [(string) $back->getKey()]])->call('submit')->assertNotified('1 unit returned');

    expect($back->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($staying->fresh()->status)->toBe(BloodUnitStatus::Issued);
});

it('returns all of the units or none, naming the unit that does not fit the one time stated (R4.2.6)', function (): void {
    [, $early] = returnSlotUnit($this);
    $this->travelTo(now()->addMinutes(20));
    [, $late] = returnSlotUnit($this);
    $this->travelTo(now()->addMinutes(15));

    // Now is inside the later unit's window and outside the earlier one's.
    expect(fn () => returnUnits($this, [$late, $early]))
        ->toThrow(ValidationException::class, 'Unit '.ShortCode::of((string) $early->getKey()));

    expect($late->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($early->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($late->fresh()->timeline()->where('action', BloodUnitAction::ReturnedUnopened)->exists())->toBeFalse();
});

it('records a unit whose window has lapsed as the correction, for a time stated inside its window (R4.2.6)', function (): void {
    [$slot, $unit] = returnSlotUnit($this);
    $issuedAt = $unit->timeline()->where('action', BloodUnitAction::Issued)->value('occured_at');

    $this->travelTo(now()->addMinutes(45));
    $unit->update(['status' => BloodUnitStatus::IssuedUnreturned]);

    // Stated now, it is outside the window; stated inside it, it is the late recording of a real return.
    expect(fn () => returnUnits($this, [$unit]))->toThrow(ValidationException::class, 'within 30 minutes');

    returnUnits($this, [$unit], Carbon::parse($issuedAt)->addMinutes(10)->format('Y-m-d H:i:s'));

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('sends a unit that came back before it expired and is recorded after to To discard, and says so (R4.2.6)', function (): void {
    [, $unit] = returnSlotUnit($this, ['expiration' => now()->addMinutes(25)]);
    $issuedAt = $unit->timeline()->where('action', BloodUnitAction::Issued)->value('occured_at');

    $this->travelTo(now()->addMinutes(40));

    returnPage($this)
        ->fillForm(['units' => [(string) $unit->getKey()], 'when' => 'earlier', 'occurred_at' => Carbon::parse($issuedAt)->addMinutes(20)->format('Y-m-d H:i:s')])
        ->call('submit')
        ->assertNotified('1 unit returned');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard);
});

it('refuses a time after the unit expired, a request changed by someone else, and a unit that is not this request\'s (R4.2.6)', function (): void {
    [, $unit] = returnSlotUnit($this, ['expiration' => now()->addMinutes(10)]);
    $this->travelTo(now()->addMinutes(20));

    expect(fn () => returnUnits($this, [$unit]))->toThrow(ValidationException::class, 'expired');

    [, $other] = returnSlotUnit($this);

    expect(fn () => returnUnits($this, [$other], null, (int) $this->request->fresh()->version + 5))
        ->toThrow(ValidationException::class, 'changed by someone else');

    $elsewhere = T::request($this->bank, $this->staff, 'O', 'POSITIVE');
    $strange = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $elsewhere->getKey(), 'request_unit_id' => T::requestUnit($elsewhere, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value)->getKey()]);

    expect(fn () => returnUnits($this, [$strange]))->toThrow(ValidationException::class, 'Only units of this request');
});

it('lists only the units of the request this facility issued, with until when each can be returned (R4.2.6)', function (): void {
    [, $issued] = returnSlotUnit($this, ['expiration' => now()->addMinutes(10)]);
    [, $lapsed] = returnSlotUnit($this);
    $lapsed->update(['status' => BloodUnitStatus::IssuedUnreturned]);
    [, $theirs] = returnSlotUnit($this);
    $theirs->update(['kept_by_verified_bsf' => $this->peer->getKey()]);
    $slot = T::requestUnit($this->request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $stored = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $this->request->getKey(), 'request_unit_id' => $slot->getKey()]);

    $action = app(ReturnRequestUnitsAction::class);
    $listed = $action->issued($this->request, $this->staff)->pluck('serial_number')->all();

    expect($listed)->toContain($issued->getKey(), $lapsed->getKey())
        ->and($listed)->toHaveCount(2)
        ->and($listed)->not->toContain($theirs->getKey(), $stored->getKey());

    // The earlier of the end of the window and the expiration.
    expect($action->returnableUntil($issued->fresh())->equalTo($issued->fresh()->expiration))->toBeTrue()
        ->and($action->returnableUntil($lapsed->fresh())->diffInMinutes(now(), true))->toBeLessThanOrEqual(30);
});

it('adds a unit of the request by scan, asking for the product code of a DIN, and refuses any other (R4.2.6, R8.1)', function (): void {
    [, $unit] = returnSlotUnit($this, ['external_din' => 'DIN-777', 'external_product_code' => 'E0002']);
    $slot = T::requestUnit($this->request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $stored = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $this->request->getKey(), 'request_unit_id' => $slot->getKey()]);

    $page = returnPage($this)->instance();
    $scan = fn (string $mode, ?string $serial, ?string $din = null, ?string $product = null, array $scanned = []): array => $page->checkScan($mode, $serial, $din, $product, $scanned);

    expect($scan('serial', 'DIN-777'))->toBe(['ok' => false, 'needsProduct' => true, 'reason' => ''])
        ->and($scan('label', null, 'DIN-777', 'E0002')['ok'])->toBeTrue()
        ->and($scan('serial', (string) $unit->getKey(), null, null, [(string) $unit->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        ->and($scan('serial', (string) $stored->getKey()))->toBe(['ok' => false, 'reason' => 'Not an issued unit of this request.']);
});

it('offers Return units only when this facility holds an issued unit of its own request, and opens only for that request (R4.2.6)', function (): void {
    $tab = fn (BloodRequest $request) => Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class]);
    $return = TestAction::make('returnUnits')->table();

    T::requestUnit($this->request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);

    $tab($this->request->fresh())->assertActionHidden($return);

    returnPage($this)->assertNotified('No unit to return')->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $this->request]));

    returnSlotUnit($this);

    $tab($this->request->fresh())
        ->assertActionVisible($return)
        ->assertActionHasUrl($return, BloodRequestResource::getUrl('return-units', ['request' => $this->request->getKey()]));

    $theirs = T::request($this->peer, $this->peerStaff, 'O', 'POSITIVE', published: true);
    T::requestUnit($theirs);

    $tab($theirs)->assertActionHidden($return);
    returnPage($this, $theirs)->assertNotFound();
});

it('leads from the unit page to its request and batch, and hides what does not apply (R4.2.6, R4.2.10)', function (): void {
    [, $unit] = returnSlotUnit($this);
    $loose = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionVisible('goToRequest')
        ->assertActionHasUrl('goToRequest', BloodRequestResource::getUrl('view', ['record' => $this->request]))
        ->assertActionHidden('goToBatch')
        ->assertActionDoesNotExist('recordReturn');

    Livewire::test(ViewBloodUnit::class, ['record' => $loose->getKey()])
        ->assertActionHidden('goToRequest')
        ->assertActionHidden('goToBatch');
});
