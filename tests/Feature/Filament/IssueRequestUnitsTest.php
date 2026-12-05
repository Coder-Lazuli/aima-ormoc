<?php

use App\Actions\IssueRequestUnitsAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\IssueRequestUnits;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Filament\Facility\Resources\BloodUnits\Pages\RecordCrossmatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.6, R4.2.5, R5.2 (drafted, B162) — Issue units: the units of this facility's own request that are on site, issued as a group in
| a wizard, all or none; the emergency tick when a unit has no passed crossmatch; and the slot menu's crossmatch window.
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

/** One of this facility's units on a slot of the request, on site by default. */
function issueSlotUnit(object $test, string $slotStatus = RequestUnitStatus::OnSite->value, array $overrides = [], string $component = 'WHOLE_BLOOD'): array
{
    $slot = T::requestUnit($test->request, $component, $slotStatus);
    $unit = T::unit($test->bank, $test->staff, BloodUnitStatus::Stored, [
        'request_id' => $test->request->getKey(),
        'request_unit_id' => $slot->getKey(),
        ...$overrides,
    ], $component);

    return [$slot, $unit];
}

function issueWizard(object $test, ?BloodRequest $request = null)
{
    return Livewire::withQueryParams(['request' => ($request ?? $test->request)->getKey()])->test(IssueRequestUnits::class);
}

function crossmatched(object $test, BloodUnit $unit): void
{
    app(RecordCrossmatchResultAction::class)->handle($unit, $test->request->patient_id, 'PASSED', $test->staff);
}

it('opens with no unit chosen, every linked unit under Linked units, and issues the units chosen together (R4.2.6)', function (): void {
    [$slotA, $a] = issueSlotUnit($this);
    [$slotB, $b] = issueSlotUnit($this);
    crossmatched($this, $a);
    crossmatched($this, $b);

    // Nothing is chosen at first, and nothing can be issued until a unit is.
    issueWizard($this)->assertSet('data.units', [])->call('submit')->assertHasErrors(['data.units']);

    issueWizard($this)
        ->fillForm(['units' => [(string) $a->getKey(), (string) $b->getKey()]])
        ->call('submit')
        ->assertNotified('2 units issued')
        ->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $this->request]));

    expect($a->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($b->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($slotA->fresh()->status)->toBe(RequestUnitStatus::Issued)
        ->and($slotB->fresh()->status)->toBe(RequestUnitStatus::Issued);
});

it('leaves a unit that is unticked, and lists only this facility\'s stored units whose slot is on site (R4.2.6)', function (): void {
    [, $ready] = issueSlotUnit($this);
    [, $staying] = issueSlotUnit($this);
    issueSlotUnit($this, RequestUnitStatus::ReadyForPickup->value);
    [, $screening] = issueSlotUnit($this, overrides: ['status' => BloodUnitStatus::Quarantined->value]);
    [, $theirs] = issueSlotUnit($this, overrides: ['kept_by_verified_bsf' => $this->peer->getKey()]);
    [, $expired] = issueSlotUnit($this, overrides: ['expiration' => now()->subHour()]);

    $eligible = app(IssueRequestUnitsAction::class)->eligible($this->request, $this->staff)->pluck('serial_number')->all();

    expect($eligible)->toContain($ready->getKey(), $staying->getKey())
        ->and($eligible)->toHaveCount(2)
        ->and($eligible)->not->toContain($screening->getKey(), $theirs->getKey(), $expired->getKey());

    crossmatched($this, $ready);
    crossmatched($this, $staying);

    issueWizard($this)->fillForm(['units' => [(string) $ready->getKey()]])->call('submit')->assertNotified('1 unit issued');

    expect($ready->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($staying->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('asks for the emergency tick only for units with no passed crossmatch, and records the skip on those alone (R4.2.5, R4.2.6)', function (): void {
    [, $passed] = issueSlotUnit($this);
    [, $bare] = issueSlotUnit($this);
    crossmatched($this, $passed);

    // Both chosen, one with no crossmatch, and no tick: refused, and nothing is issued.
    issueWizard($this)->fillForm(['units' => [(string) $passed->getKey(), (string) $bare->getKey()]])->call('submit')->assertHasErrors(['data.emergency_crossmatch_skip']);

    expect($passed->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($bare->fresh()->status)->toBe(BloodUnitStatus::Stored);

    issueWizard($this)->fillForm(['units' => [(string) $passed->getKey(), (string) $bare->getKey()], 'emergency_crossmatch_skip' => true])->call('submit')->assertNotified('2 units issued');

    $note = fn (BloodUnit $unit): string => (string) $unit->timeline()->where('action', BloodUnitAction::Issued)->value('description');

    expect($note($passed))->toBe('Issued from controlled storage.')
        ->and($note($bare))->toContain('without a passed crossmatch');
});

it('needs no emergency tick when every ticked unit is crossmatched, or when the unit without one is unticked (R4.2.5)', function (): void {
    [, $passed] = issueSlotUnit($this);
    [, $bare] = issueSlotUnit($this);
    crossmatched($this, $passed);

    issueWizard($this)->fillForm(['units' => [(string) $passed->getKey()]])->call('submit')->assertHasNoFormErrors();

    expect($passed->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($bare->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('issues all of the units or none, when one of them is refused (R4.2.6)', function (): void {
    [, $first] = issueSlotUnit($this);
    [$slot, $second] = issueSlotUnit($this);
    crossmatched($this, $first);
    crossmatched($this, $second);

    // The second unit's slot is no longer on site by the time Issue units is pressed.
    $slot->update(['status' => RequestUnitStatus::ReadyForPickup->value]);

    expect(fn () => app(IssueRequestUnitsAction::class)->handle($this->request, $this->staff, [(string) $first->getKey(), (string) $second->getKey()], null, false, null, (int) $this->request->version))
        ->toThrow(ValidationException::class, 'on site');

    expect($first->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($first->fresh()->timeline()->where('action', BloodUnitAction::Issued)->exists())->toBeFalse()
        ->and($second->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('refuses a request changed by someone else since the page was read, and a unit that is not this request\'s (R4.2.6)', function (): void {
    [, $unit] = issueSlotUnit($this);
    [, $other] = issueSlotUnit($this);
    crossmatched($this, $unit);
    crossmatched($this, $other);

    $action = app(IssueRequestUnitsAction::class);

    expect(fn () => $action->handle($this->request, $this->staff, [(string) $unit->getKey()], null, false, null, $this->request->version + 5))
        ->toThrow(ValidationException::class, 'changed by someone else');

    $elsewhere = T::request($this->bank, $this->staff, 'O', 'POSITIVE');
    $foreign = T::requestUnit($elsewhere, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $strange = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $elsewhere->getKey(), 'request_unit_id' => $foreign->getKey()]);

    expect(fn () => $action->handle($this->request, $this->staff, [(string) $strange->getKey()], null, true, null, (int) $this->request->version))
        ->toThrow(ValidationException::class, 'Only units of this request');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('opens only for this facility\'s own request, and says so when nothing is ready (R4.2.6)', function (): void {
    $theirs = T::request($this->peer, $this->peerStaff, 'O', 'POSITIVE', published: true);
    T::requestUnit($theirs, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);

    issueWizard($this, $theirs)->assertNotFound();

    // Nothing on site yet: back to the request, with the reason.
    T::requestUnit($this->request, 'WHOLE_BLOOD', RequestUnitStatus::Pending->value);

    issueWizard($this)->assertNotified('Units cannot be issued now')->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $this->request]));
});

it('offers Issue units on the Units requested tab of an own request, disabled with the reason when nothing is ready, and not on another facility\'s (R4.2.6)', function (): void {
    $tab = fn (BloodRequest $request) => Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class]);
    $issue = TestAction::make('issueUnits')->table();

    $tab($this->request)->assertActionVisible($issue)->assertActionDisabled($issue);

    [, $unit] = issueSlotUnit($this);

    $tab($this->request->fresh())
        ->assertActionEnabled($issue)
        ->assertActionHasUrl($issue, BloodRequestResource::getUrl('issue-units', ['request' => $this->request->getKey()]));

    $this->request->update(['status' => BloodRequestStatus::Cancelled->value]);

    $tab($this->request->fresh())->assertActionDisabled($issue);

    $theirs = T::request($this->peer, $this->peerStaff, 'O', 'POSITIVE', published: true);
    T::requestUnit($theirs);

    $tab($theirs)->assertActionHidden($issue);
});

it('records a crossmatch for the slot\'s unit from the slot menu, in a window with a way on to another request (R4.2.5)', function (): void {
    [$slot, $unit] = issueSlotUnit($this);
    $tab = fn () => Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $this->request->fresh(), 'pageClass' => ViewBloodRequest::class]);

    // The window leads on to the Record crossmatch wizard, where another request can be chosen.
    $window = $tab()->mountTableAction('recordCrossmatch', $slot)->instance()->getMountedAction();
    $another = collect($window->getModalFooterActions())->first(fn ($action): bool => $action->getName() === 'anotherRequest');

    expect($another->getUrl())->toBe(RecordCrossmatch::getUrl(['unit' => $unit->getKey()]));

    $tab()->callTableAction('recordCrossmatch', $slot, ['result' => 'PASSED'])->assertHasNoTableActionErrors();

    expect($unit->fresh()->timeline()->where('action', BloodUnitAction::PassedCrossmatching)->where('request_id', $this->request->getKey())->count())->toBe(1);

    // A pair is crossmatched once: the item is disabled, with the reason.
    $tab()->assertTableActionDisabled('recordCrossmatch', $slot);
});

it('unlinks the unit and reopens the slot when the crossmatch is incompatible (R4.2.5)', function (): void {
    [$slot, $unit] = issueSlotUnit($this, RequestUnitStatus::ReadyForPickup->value);

    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $this->request->fresh(), 'pageClass' => ViewBloodRequest::class])
        ->callTableAction('recordCrossmatch', $slot, ['result' => 'FAILED']);

    expect($unit->fresh()->request_unit_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('hides the crossmatch for a slot with no unit and disables it for a unit another facility holds (R4.2.5)', function (): void {
    $empty = T::requestUnit($this->request, 'WHOLE_BLOOD');
    [$sent] = issueSlotUnit($this, RequestUnitStatus::ReadyForPickup->value, ['kept_by_verified_bsf' => $this->peer->getKey()]);

    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $this->request->fresh(), 'pageClass' => ViewBloodRequest::class])
        ->assertTableActionHidden('recordCrossmatch', $empty)
        ->assertTableActionVisible('recordCrossmatch', $sent)
        ->assertTableActionDisabled('recordCrossmatch', $sent);
});

it('says why each linked unit cannot be issued now, in one place for the list, the scan and the issue (R4.2.6)', function (): void {
    [, $ready] = issueSlotUnit($this);
    [, $waiting] = issueSlotUnit($this, RequestUnitStatus::ReadyForPickup->value);
    [, $screening] = issueSlotUnit($this, overrides: ['status' => BloodUnitStatus::Quarantined->value]);
    [, $theirs] = issueSlotUnit($this, overrides: ['kept_by_verified_bsf' => $this->peer->getKey()]);
    [, $expired] = issueSlotUnit($this, overrides: ['expiration' => now()->subHour()]);

    $action = app(IssueRequestUnitsAction::class);
    $linked = $action->linked($this->request);
    $reason = fn (BloodUnit $unit): ?string => $action->refusal($linked->firstWhere('serial_number', $unit->getKey()), $this->staff);

    expect($linked)->toHaveCount(5)
        ->and($reason($ready))->toBeNull()
        ->and($reason($waiting))->toContain('Not on site yet')
        ->and($reason($screening))->toContain('Still in screening')
        ->and($reason($theirs))->toBe('Held by another facility.')
        ->and($reason($expired))->toBe('Past its expiration.');
});

it('adds a unit of the request by scan to the units to issue, asking for the product code of a DIN, and refuses any other (R4.2.6, R8.1)', function (): void {
    [, $unit] = issueSlotUnit($this, overrides: ['external_din' => 'DIN-555', 'external_product_code' => 'E0001']);
    [, $waiting] = issueSlotUnit($this, RequestUnitStatus::ReadyForPickup->value);
    $elsewhere = T::request($this->bank, $this->staff, 'O', 'POSITIVE');
    $strange = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $elsewhere->getKey(), 'request_unit_id' => T::requestUnit($elsewhere, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value)->getKey()]);

    $page = issueWizard($this)->instance();
    $scan = fn (string $mode, ?string $serial, ?string $din = null, ?string $product = null, array $scanned = []): array => $page->checkScan($mode, $serial, $din, $product, $scanned);

    expect($scan('serial', 'DIN-555'))->toBe(['ok' => false, 'needsProduct' => true, 'reason' => ''])
        ->and($scan('label', null, 'DIN-555', 'E0001')['ok'])->toBeTrue()
        ->and($scan('label', null, 'DIN-555', 'E0001', [(string) $unit->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        ->and($scan('serial', (string) $waiting->getKey())['ok'])->toBeFalse()
        ->and($scan('serial', (string) $waiting->getKey())['reason'])->toContain('Not on site yet')
        ->and($scan('serial', (string) $strange->getKey()))->toBe(['ok' => false, 'reason' => 'Not a unit of this request that this facility holds.']);
});
