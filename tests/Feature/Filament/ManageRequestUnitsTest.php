<?php

use App\Actions\LinkUnitsToRequestAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ManageRequestUnits;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R5.2, B149 — Manage units on this facility's own request: its units are chosen when it opens, its own can be taken
| off and others added straight onto the slots (no batch), with one reason for those taken off. Units other facilities sent in
| their batches are shown with who holds them; an administrator declines one here while its slot awaits screening or is ready
| for pickup, and past that it cannot be taken off. Only an own, open request is for this page.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Holding Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'STAFF');
    $this->peer = T::facility('Requesting Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Requester', 'Admin')), $this->peer, 'ADMINISTRATOR');

    $this->request = T::request($this->bank, $this->staff, 'O', 'POSITIVE', published: true);
    $this->wb1 = T::requestUnit($this->request, 'WHOLE_BLOOD');
    $this->wb2 = T::requestUnit($this->request, 'WHOLE_BLOOD');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

function ownUnit(object $test, array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored, string $component = 'WHOLE_BLOOD'): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides, $component);
}

function ownWizard(object $test, array $with = [])
{
    $page = Livewire::withQueryParams(['request' => $test->request->getKey()])->test(ManageRequestUnits::class);

    // An empty fill would clear the units the page opened with.
    return $with === [] ? $page : $page->fillForm($with);
}

function ownLink(object $test, array $units): void
{
    app(LinkUnitsToRequestAction::class)->handle($test->staff, $test->request, array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units));
}

it('opens on an own request with its units chosen, and refuses another facility\'s request and one that is no longer open (R4.2.10)', function (): void {
    $unit = ownUnit($this);
    ownLink($this, [$unit]);

    ownWizard($this)
        ->assertSet('requestId', $this->request->getKey())
        ->assertSet('saved', [$unit->getKey()])
        ->assertSet('data.units', [$unit->getKey()]);

    $theirs = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true);
    T::requestUnit($theirs, 'WHOLE_BLOOD');

    Livewire::withQueryParams(['request' => $theirs->getKey()])->test(ManageRequestUnits::class)->assertNotFound();

    // Nothing open any more: every slot taken off the request's list by its cancelling.
    $done = T::request($this->bank, $this->staff, 'O', 'POSITIVE', published: true);
    $done->update(['status' => 'CANCELLED']);

    Livewire::withQueryParams(['request' => $done->getKey()])->test(ManageRequestUnits::class)
        ->assertNotified('Units cannot be changed now')
        ->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $done]));
});

it('lists the units that fit the slots, those the request has already holding theirs, and finds them by serial number (R4.2.7, R5.2)', function (): void {
    $fits = ownUnit($this);
    ownUnit($this, ['type' => 'A']);
    ownUnit($this, component: 'PLATELETS');
    ownUnit($this, status: BloodUnitStatus::Quarantined);

    $page = ownWizard($this);
    $cards = $page->instance()->openUnits()['cards'];

    expect(array_column($cards, 'serial'))->toBe([$fits->getKey()])
        ->and($cards[0]['url'])->toBe(BloodUnitResource::getUrl('view', ['record' => $fits->getKey()]))
        ->and($page->instance()->openUnits(added: [$fits->getKey()])['total'])->toBe(0);
});

it('answers each scan at once, counting the slots the page has taken and the ones it has freed (R4.2.10, R5.2)', function (): void {
    $linkedOne = ownUnit($this);
    $linkedTwo = ownUnit($this);
    ownLink($this, [$linkedOne, $linkedTwo]);
    $new = ownUnit($this);
    $wrong = ownUnit($this, ['type' => 'A']);
    $screening = ownUnit($this, status: BloodUnitStatus::Quarantined);
    $theirs = T::unit($this->peer, $this->peerAdmin, BloodUnitStatus::Stored);

    $page = ownWizard($this);
    $ask = fn (string $serial, array $scanned): array => $page->instance()->checkScan('serial', $serial, null, null, array_map('strval', $scanned));
    $both = [$linkedOne->getKey(), $linkedTwo->getKey()];

    // Both slots hold a unit: nothing more fits, until one is taken off.
    expect($ask($new->getKey(), $both)['reason'])->toBe('The request has no open slot for this component.')
        ->and($ask($new->getKey(), [$linkedOne->getKey()])['ok'])->toBeTrue()
        // A unit the request has, taken off and scanned again, is put back.
        ->and($ask($linkedTwo->getKey(), [$linkedOne->getKey()])['ok'])->toBeTrue()
        ->and($ask($new->getKey(), [$new->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        ->and($ask($wrong->getKey(), [$linkedOne->getKey()]))->toBe(['ok' => false, 'reason' => 'Not the request\'s blood type.'])
        ->and($ask($screening->getKey(), [$linkedOne->getKey()]))->toBe(['ok' => false, 'reason' => 'Still in screening: it can be linked to a request once it is stored.'])
        ->and($ask($theirs->getKey(), $both))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.']);
});

it('puts units straight onto the slots, on site, with no batch, and goes back to the request (R4.2.10, R5.2)', function (): void {
    $one = ownUnit($this);
    $two = ownUnit($this);

    ownWizard($this, ['units' => [(string) $one->getKey(), (string) $two->getKey()], 'notes' => 'For the ward.'])
        ->call('submit')
        ->assertNotified()
        ->assertRedirect(BloodRequestResource::getUrl('view', ['record' => $this->request]));

    expect(BloodBatch::query()->count())->toBe(0)
        ->and($one->fresh()->request_unit_id)->toBe($this->wb1->getKey())
        ->and($two->fresh()->request_unit_id)->toBe($this->wb2->getKey())
        ->and($one->fresh()->batch_id)->toBeNull()
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('takes a unit off and adds another in one submit, with one reason, and asks for it (R4.2.10)', function (): void {
    $linked = ownUnit($this);
    $other = ownUnit($this);
    ownLink($this, [$linked, $other]);
    $new = ownUnit($this);

    // Both slots hold a unit, and the new one takes the slot the first leaves.
    ownWizard($this, ['units' => [(string) $other->getKey(), (string) $new->getKey()], 'reason' => ''])
        ->call('submit')
        ->assertHasFormErrors(['reason' => 'required']);

    expect($linked->fresh()->request_unit_id)->not->toBeNull();

    ownWizard($this, ['units' => [(string) $other->getKey(), (string) $new->getKey()], 'reason' => 'Wrong unit.'])
        ->call('submit')
        ->assertNotified();

    expect($linked->fresh()->request_unit_id)->toBeNull()
        ->and($new->fresh()->request_unit_id)->not->toBeNull()
        ->and($other->fresh()->request_unit_id)->not->toBeNull();

    ownWizard($this)->call('submit')->assertNotified('Nothing was changed');
});

it('changes nothing when part of the change is refused, and when someone else changed the request meanwhile (R4.2.10)', function (): void {
    $linked = ownUnit($this);
    ownLink($this, [$linked]);
    $expired = ownUnit($this, ['expiration' => now()->subDay()]);

    // The unit to add is refused, so the unit to take off stays.
    ownWizard($this, ['units' => [(string) $expired->getKey()], 'reason' => 'Swap.'])->call('submit')->assertNotified('Nothing was changed');

    expect($linked->fresh()->request_unit_id)->not->toBeNull();

    $page = ownWizard($this);
    $this->request->update(['version' => $this->request->version + 1]);

    $page->fillForm(['units' => [], 'reason' => 'Late.'])->call('submit')->assertNotified('Nothing was changed');

    expect($linked->fresh()->request_unit_id)->not->toBeNull();
});

/** Another facility's unit on the request, in its open batch, with the page opened by this facility's own administrator. */
function theirUnitAsAdmin(object $test): array
{
    $admin = T::staff(T::user(T::profile('Boss', 'Admin')), $test->bank, 'ADMINISTRATOR');
    $theirs = T::unit($test->peer, $test->peerAdmin, BloodUnitStatus::Stored);
    $batch = app(LinkUnitsToRequestAction::class)->handle($test->peerAdmin, $test->request, [(string) $theirs->getKey()])['batch'];

    $test->actingAs($admin->user, 'facility');

    return [$theirs->fresh(), $batch];
}

it('lets an administrator decline another facility\'s unit from Manage units while its slot awaits screening or is ready for pickup, which reopens the slot (R4.2.10, R5.2)', function (): void {
    [$theirs, $batch] = theirUnitAsAdmin($this);
    $slot = $theirs->requestUnit;

    ownWizard($this)->assertSet('data.units', [(string) $theirs->getKey()]);

    ownWizard($this, ['units' => [], 'reason' => 'We found stock of our own.'])
        ->assertSee('Declined from other facilities')
        ->call('submit')
        ->assertNotified('Request '.$this->request->reference().': 1 unit declined');

    expect($theirs->fresh()->request_unit_id)->toBeNull()
        ->and($theirs->fresh()->batch_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($slot->timeline()->latest('id')->first()->action)->toBe(RequestUnitAction::RequesterDeclined);
});

it('leaves another facility\'s unit locked when the viewer is not an administrator or its slot is past ready for pickup (R5.2)', function (): void {
    $theirs = T::unit($this->peer, $this->peerAdmin, BloodUnitStatus::Stored);
    app(LinkUnitsToRequestAction::class)->handle($this->peerAdmin, $this->request, [(string) $theirs->getKey()]);

    // Plain staff: the reason says who can.
    ownWizard($this)->assertSee('Only an administrator can decline');

    [$other] = theirUnitAsAdmin($this);
    $theirs->fresh()->requestUnit->update(['status' => RequestUnitStatus::InTransit]);
    $other->fresh()->requestUnit->update(['status' => RequestUnitStatus::InTransit]);

    $page = ownWizard($this, ['units' => [], 'reason' => 'Not wanted.']);

    expect($page->html())->toContain('can only be declined while the slot is awaiting screening or ready for pickup');

    $page->call('submit')->assertNotified('Nothing was changed');

    expect($other->fresh()->request_unit_id)->not->toBeNull();
});

it('shows another facility\'s unit on the request with who holds it and its batch, only as the incoming page allows, and does not let plain staff take it off (R4.2.10, R7.4)', function (): void {
    $mine = ownUnit($this);
    ownLink($this, [$mine]);
    $theirs = T::unit($this->peer, $this->peerAdmin, BloodUnitStatus::Stored, ['external_din' => 'SECRET-DIN', 'external_product_code' => 'SECRET-PRODUCT']);
    $batch = app(LinkUnitsToRequestAction::class)->handle($this->peerAdmin, $this->request, [(string) $theirs->getKey()])['batch'];

    $page = ownWizard($this)->assertSet('saved', fn (array $saved): bool => in_array((string) $theirs->getKey(), $saved, true) && in_array((string) $mine->getKey(), $saved, true));
    $html = $page->html();

    expect($html)->toContain('Only an administrator can decline')
        ->and($html)->toContain('Requesting Blood Bank')
        ->and($html)->toContain($batch->reference())
        ->and($html)->not->toContain('SECRET-DIN')
        ->and($html)->not->toContain('SECRET-PRODUCT');

    // Taking this facility's own unit off leaves the other's on the request, whatever the page sends.
    ownWizard($this, ['units' => [], 'reason' => 'Not needed.'])->call('submit')->assertNotified();

    expect($mine->fresh()->request_unit_id)->toBeNull()
        ->and($theirs->fresh()->request_unit_id)->not->toBeNull();
});

it('shows the request and what changes on the Review step (R4.2.10)', function (): void {
    $linked = ownUnit($this);
    ownLink($this, [$linked]);
    $new = ownUnit($this);

    ownWizard($this, ['units' => [(string) $new->getKey()]])
        ->assertSee('Straight onto the request')
        ->assertSee('Requested Patient')
        ->assertSee('Adding')
        ->assertSee('Taking out')
        ->assertSee(ShortCode::of($new->getKey()))
        ->assertSee(ShortCode::of($linked->getKey()));
});

it('has a trail that ends on the page, here under the request and in Create batch under Outbound batches (R4.2.10)', function (): void {
    // First, before any query string is set: a request in it would send Create batch to the own request's page.
    $trail = array_values(Livewire::test(CreateBatch::class)->instance()->getBreadcrumbs());

    expect($trail)->toContain('Outbound batches')->and(end($trail))->toBe('Create new batch');

    $trail = array_values(ownWizard($this)->instance()->getBreadcrumbs());

    expect($trail)->toContain('Our Requests')->toContain(ShortCode::of($this->request->getKey()))->and(end($trail))->toBe('Manage units');
});

it('says a scanned number is a DIN, asking for the product code, and then finds the unit by both (R8.1, R4.2.10)', function (): void {
    $unit = ownUnit($this, ['external_din' => 'DIN-777', 'external_product_code' => 'E0001']);
    T::unit($this->peer, $this->peerAdmin, BloodUnitStatus::Stored, ['external_din' => 'DIN-PEER', 'external_product_code' => 'E0001']);

    $page = ownWizard($this);

    expect($page->instance()->checkScan('serial', 'DIN-777', null, null, []))->toBe(['ok' => false, 'needsProduct' => true, 'reason' => ''])
        ->and($page->instance()->checkScan('label', null, 'DIN-777', 'E0001', [])['ok'])->toBeTrue()
        ->and($page->instance()->checkScan('label', null, 'DIN-777', 'E9999', []))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.'])
        // A DIN only another facility holds is not asked for.
        ->and($page->instance()->checkScan('serial', 'DIN-PEER', null, null, []))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.']);

    expect($unit->fresh()->external_din)->toBe('DIN-777');
});
