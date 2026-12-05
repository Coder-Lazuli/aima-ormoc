<?php

use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Policies\BloodRequestUnitPolicy;
use Tests\Support\BloodUnitFixtures as T;

/*
| BloodRequestUnitPolicy — the R5.2 slot-decision abilities.
|
| earmarkUnit / releaseUnit / cancelUnit all delegate to
| BloodRequestVisibility for "may this account act on requests at all", so the
| complete matrix lives here rather than being restated in each Filament test.
|
| Deliberately a policy for the slot rather than for its parent request: a
| Filament row action authorizes against its own record's model, and the gates
| below are all about the slot.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->other = T::facility('Maasin Blood Bank');
    $this->third = T::facility('Tacloban Blood Bank');
    $this->admin = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile()), $this->bank, 'STAFF');
});

function slotCan(string $ability, BsfStaffAccount $staff, BloodRequestUnit $slot): bool
{
    return app(BloodRequestUnitPolicy::class)->{$ability}($staff->user, $slot);
}

function r52PolicySlot(
    BsfVerified $bank,
    BsfStaffAccount $staff,
    string $status = RequestUnitStatus::ReadyForPickup->value,
    bool $published = true,
): BloodRequestUnit {
    return T::requestUnit(T::request($bank, $staff, published: $published), 'WHOLE_BLOOD', $status);
}

/** A ready-for-pickup slot of $this->bank's request with a unit held by $holder's facility linked to it. */
function r52LinkedSlot(BsfVerified $holderFacility, BsfStaffAccount $holder, BsfStaffAccount $requester): BloodRequestUnit
{
    $slot = r52PolicySlot($requester->bsfVerified, $requester);
    T::unit($holderFacility, $holder, BloodUnitStatus::Stored, ['request_id' => $slot->blood_request_id, 'request_unit_id' => $slot->getKey()]);

    return $slot->refresh();
}

it('offers Release from request to the staff of the facility holding the unit, whoever made the request (R4.2.7, R5.2)', function (): void {
    $own = r52LinkedSlot($this->bank, $this->admin, $this->admin);
    $peer = T::staff(T::user(T::profile()), $this->other, 'STAFF');
    $fromPeer = r52LinkedSlot($this->other, $peer, $this->admin);

    expect(slotCan('releaseUnit', $this->clerk, $own))->toBeTrue()
        ->and(slotCan('releaseUnit', $peer, $fromPeer))->toBeTrue();
});

it('offers it to the requester for a unit that comes from another facility, any role, since the item says why when it cannot be used (R5.2)', function (): void {
    $peer = T::staff(T::user(T::profile()), $this->other, 'ADMINISTRATOR');
    $slot = r52LinkedSlot($this->other, $peer, $this->admin);

    expect(slotCan('releaseUnit', $this->clerk, $slot))->toBeTrue()
        ->and(slotCan('releaseUnit', $this->admin, $slot))->toBeTrue();
});

it('offers it to no one who is neither the holder nor the requester', function (): void {
    $slot = r52LinkedSlot($this->bank, $this->admin, $this->admin);
    $stranger = T::staff(T::user(T::profile()), $this->third, 'ADMINISTRATOR');

    expect(slotCan('releaseUnit', $stranger, $slot))->toBeFalse();
});

it('offers it on no slot without a unit, and on no unverified-facility request (R5.2)', function (): void {
    $empty = r52PolicySlot($this->bank, $this->admin);
    $request = T::request($this->bank, $this->admin, forUnverifiedFacility: T::unverifiedFacility());
    $paper = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::ReadyForPickup->value);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['request_id' => $request->getKey(), 'request_unit_id' => $paper->getKey()]);

    expect(slotCan('releaseUnit', $this->admin, $empty))->toBeFalse()
        ->and(slotCan('releaseUnit', $this->admin, $paper->refresh()))->toBeFalse();
});

it('lets an administrator of the requesting facility cancel a slot, and refuses plain staff (R5.2)', function (): void {
    $slot = r52PolicySlot($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    expect(slotCan('cancelUnit', $this->admin, $slot))->toBeTrue()
        ->and(slotCan('cancelUnit', $this->clerk, $slot))->toBeFalse();
});

it('refuses a cancellation to the facility named on the slot: the request is the requester\'s own (R5.2)', function (): void {
    $slot = r52PolicySlot($this->bank, $this->admin);
    $slot->update(['handling_bsf_verified_id' => $this->other->getKey()]);
    $peer = T::staff(T::user(T::profile()), $this->other, 'ADMINISTRATOR');

    expect(slotCan('cancelUnit', $peer, $slot))->toBeFalse();
});

it('refuses a cancellation from a facility involved in neither role', function (): void {
    $slot = r52PolicySlot($this->bank, $this->admin);
    $peer = T::staff(T::user(T::profile()), $this->third, 'ADMINISTRATOR');

    expect(slotCan('cancelUnit', $peer, $slot))->toBeFalse();
});

it('refuses every decision to a suspended account even at the requesting facility', function (string $ability): void {
    $slot = r52LinkedSlot($this->bank, $this->admin, $this->admin);
    $slot->update(['status' => RequestUnitStatus::Pending->value]);
    $this->admin->update(['suspended' => true]);

    expect(slotCan($ability, $this->admin, $slot))->toBeFalse();
})->with(['releaseUnit', 'cancelUnit']);
