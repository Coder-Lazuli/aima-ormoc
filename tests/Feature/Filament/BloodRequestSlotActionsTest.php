<?php

use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.2 — the slot-decision surface on a request.
|
| The surface only: whether a decision succeeds, and what it derives, belong to
| R52RequestUnitDecisionsTest, and who may take it to
| BloodRequestPolicyTest. What is asserted here is that the action is offered
| to the people entitled to it and hidden from everyone else, so staff are never
| invited into a refusal.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->peer = T::facility('Maasin Blood Bank');
    $this->adminUser = T::user(T::profile('Head', 'Bank'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');
    $this->clerkUser = T::user(T::profile());
    $this->clerk = T::staff($this->clerkUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);
});

/** @return array{0: BloodRequest, 1: BloodRequestUnit, 2: BloodUnit|null} */
function r52Slot(string $status = 'READY_FOR_PICKUP', bool $withUnit = true): array
{
    $request = T::request(Filament::getTenant(), Filament::auth()->user()->bsfStaffAccount, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', $status);
    $unit = null;

    if ($withUnit) {
        $unit = T::unit(Filament::getTenant(), Filament::auth()->user()->bsfStaffAccount, BloodUnitStatus::Stored, [
            'request_id' => $request->getKey(),
            'request_unit_id' => $slot->getKey(),
        ]);
    }

    return [$request, $slot, $unit];
}

it('releases the unit this facility holds from the request page, and reopens the slot (R4.2.7, R5.2)', function (): void {
    [, $slot, $unit] = r52Slot();

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])
        ->assertTableActionEnabled('releaseFromRequest', $slot)
        ->callTableAction('releaseFromRequest', $slot, ['reason' => 'Wrong component for this patient.'])
        ->assertHasNoTableActionErrors();

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->fresh()->request_unit_id)->toBeNull();
});

it('offers Release from request to a plain staff account for a unit its facility holds (R4.2.7)', function (): void {
    [, $slot] = r52Slot();
    $this->actingAs($this->clerkUser, 'facility');

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertTableActionVisible('releaseFromRequest', $slot);
});

it('lets the facility holding the unit release it from another facility\'s published request (R4.2.7, R5.2)', function (): void {
    [$request, $slot] = r52Slot(withUnit: false);
    $peerUser = T::user(T::profile('Holder', 'Peer'));
    $peerStaff = T::staff($peerUser, $this->peer, 'STAFF');
    $unit = T::unit($this->peer, $peerStaff, BloodUnitStatus::Stored, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    $this->actingAs($peerUser, 'facility');
    Filament::setTenant($this->peer);

    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class])
        ->callTableAction('releaseFromRequest', $slot, ['reason' => 'Needed for another patient.'])
        ->assertHasNoTableActionErrors();

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->fresh()->request_unit_id)->toBeNull();
});

it('lets the requester decline a unit that comes from another facility, an administrator only (R5.2)', function (): void {
    [$request, $slot] = r52Slot(withUnit: false);
    $holder = T::staff(T::user(T::profile('Holder', 'Peer')), $this->peer, 'STAFF');
    $unit = T::unit($this->peer, $holder, BloodUnitStatus::Stored, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    $this->actingAs($this->clerkUser, 'facility');
    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class])
        ->assertTableActionVisible('releaseFromRequest', $slot)
        ->assertTableActionDisabled('releaseFromRequest', $slot);

    $this->actingAs($this->adminUser, 'facility');
    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class])
        ->callTableAction('releaseFromRequest', $slot, ['reason' => 'Wrong component for this patient.'])
        ->assertHasNoTableActionErrors();

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->fresh()->request_unit_id)->toBeNull();
});

it('does not offer Release from request where it is nobody\'s: an uninvolved facility, a slot with no unit, a paper request (R5.2)', function (): void {
    [$request, $slot] = r52Slot();
    [, $empty] = r52Slot(RequestUnitStatus::Pending->value, false);
    $paper = T::request($this->bank, $this->admin, forUnverifiedFacility: T::unverifiedFacility());
    $paperSlot = T::requestUnit($paper, 'WHOLE_BLOOD', RequestUnitStatus::ReadyForPickup->value);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['request_id' => $paper->getKey(), 'request_unit_id' => $paperSlot->getKey()]);

    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $empty->request, 'pageClass' => ViewBloodRequest::class])
        ->assertTableActionHidden('releaseFromRequest', $empty);
    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $paper, 'pageClass' => ViewBloodRequest::class])
        ->assertTableActionHidden('releaseFromRequest', $paperSlot);

    $third = T::facility('Tacloban Blood Bank');
    $stranger = T::user(T::profile('Stranger', 'Third'));
    T::staff($stranger, $third, 'ADMINISTRATOR');
    $this->actingAs($stranger, 'facility');
    Filament::setTenant($third);

    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class])
        ->assertTableActionHidden('releaseFromRequest', $slot);
});

it('shows Release from request disabled once the slot is past release (R4.2.7)', function (): void {
    [, $slot] = r52Slot(RequestUnitStatus::Issued->value);

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertTableActionVisible('releaseFromRequest', $slot)->assertTableActionDisabled('releaseFromRequest', $slot);
});

it('offers a cancellation to an administrator of the requesting facility only, with a reason written by staff (R5.2)', function (): void {
    [, $slot] = r52Slot();
    $this->actingAs($this->clerkUser, 'facility');

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertTableActionHidden('cancel', $slot);

    // The facility handling the slot has its own unit to take back, not the request to close.
    $slot->update(['handling_bsf_verified_id' => $this->peer->getKey()]);
    $peerUser = T::user(T::profile('Peer', 'Admin'));
    T::staff($peerUser, $this->peer, 'ADMINISTRATOR');
    $this->actingAs($peerUser, 'facility');
    Filament::setTenant($this->peer);

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertTableActionHidden('cancel', $slot);

    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])
        ->callTableAction('cancel', $slot, ['reason' => 'The patient was discharged.'])
        ->assertHasNoTableActionErrors();

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($slot->timeline()->latest('id')->first()->description)->toBe('The patient was discharged.');
});

it('offers no cancellation on a slot that is already cancelled or past it (R5.1)', function (string $status): void {
    [, $eligible] = r52Slot(RequestUnitStatus::Pending->value, false);
    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $eligible->request, 'pageClass' => ViewBloodRequest::class])
        ->assertTableActionVisible('cancel', $eligible);

    [, $slot] = r52Slot($status, false);
    $this->actingAs($this->adminUser, 'facility');

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertTableActionHidden('cancel', $slot);
})->with([
    RequestUnitStatus::Cancelled->value,
    RequestUnitStatus::Issued->value,
    RequestUnitStatus::InTransit->value,
]);

it('shows the handling facility and the unit standing to the requesting facility', function (): void {
    [, $slot] = r52Slot();
    $slot->update(['handling_bsf_verified_id' => $this->peer->getKey()]);

    // R7.4-TAC admits the requesting facility, and R7.4-AC/TAC admits the unit's
    // current custodian - which here is the requesting facility itself.
    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])
        ->assertSeeText($this->peer->full_name)
        ->assertSeeText('Reserved');
});

it('shows the handling facility to the facility named in it', function (): void {
    [, $slot] = r52Slot();
    $slot->update(['handling_bsf_verified_id' => $this->peer->getKey()]);

    $peerUser = T::user(T::profile('Peer', 'Clerk'));
    $this->actingAs(T::staff($peerUser, $this->peer, 'ADMINISTRATOR')->user, 'facility');
    Filament::setTenant($this->peer);

    // R7.4-TAC: the field is visible to "the facility named in the field itself",
    // which is the peer handling this slot.
    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertSeeText($this->peer->full_name);
});

it('withholds the handling facility and the unit standing from an uninvolved facility', function (): void {
    [, $slot] = r52Slot();
    $slot->update(['handling_bsf_verified_id' => $this->peer->getKey()]);

    $strangerBank = T::facility('Tacloban Blood Bank');
    $stranger = T::staff(T::user(T::profile()), $strangerBank, 'ADMINISTRATOR');
    $this->actingAs($stranger->user, 'facility');
    Filament::setTenant($strangerBank);

    // The slot itself stays readable - R7.4's facility tier opens per-slot status
    // network-wide once published. The two things it holds back are the facility
    // named on the slot, which is not this viewer nor this viewer's patient, and
    // the linked unit's standing, which is the custodian's alone.
    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])
        ->assertDontSeeText($this->peer->full_name)
        ->assertDontSeeText('Reserved');
});

it('keeps the linked unit serial readable even where its standing is withheld', function (): void {
    [$request, $slot, $unit] = r52Slot();
    $slot->update(['handling_bsf_verified_id' => $this->peer->getKey()]);

    $strangerBank = T::facility('Tacloban Blood Bank');
    $stranger = T::staff(T::user(T::profile()), $strangerBank, 'ADMINISTRATOR');
    $this->actingAs($stranger->user, 'facility');
    Filament::setTenant($strangerBank);

    // The serial is the identifier the slot is referred by, and R7.4-AC/TAC
    // withholds field-level data, not the name a slot is known by.
    expect($unit)->not->toBeNull();

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertSeeText($unit->getKey());
});

it('no longer has a slot action to link a stored unit: units are linked from the request\'s page (R4.2.10, R5.2)', function (): void {
    [, $slot] = r52Slot(RequestUnitStatus::Pending->value, false);

    Livewire::test(UnitsRelationManager::class, [
        'ownerRecord' => $slot->request,
        'pageClass' => ViewBloodRequest::class,
    ])->assertTableActionDoesNotExist('earmark', record: $slot);
});
