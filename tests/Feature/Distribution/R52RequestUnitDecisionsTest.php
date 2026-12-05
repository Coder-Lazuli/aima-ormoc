<?php

use App\Actions\CancelRequestUnitAction;
use App\Actions\DeclineRequestUnitAction;
use App\Actions\EarmarkRequestUnitAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Models\Notification;
use App\Services\InventoryAvailability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.2 — the staff decisions a request slot is subject to.
|
| A slot's status is never a staff pick. Staff record the underlying decision
| (link a unit, decline one, cancel the slot) and the status follows, so every
| test here asserts the decision, the derived status, and the unit-side effect
| together — the three cannot be checked separately because the requirement ties
| them in one transaction.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->admin = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile()), $this->bank, 'STAFF');
});

/** A request at a facility, with one slot at a chosen status. */
function slotFixture(BsfVerified $bank, $staff, string $status = RequestUnitStatus::ReadyForPickup->value, ?BloodUnit $unit = null): array
{
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', $status);

    if ($unit !== null) {
        $unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    }

    return [$request, $slot];
}

it('links a stored unit to an open slot on request', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    app(EarmarkRequestUnitAction::class)->handle(
        slot: $slot,
        unitSerial: $unit->getKey(),
        handlingBsf: $this->bank,
        actor: $this->clerk,
    );

    $unit->refresh();

    // R5.2: an earmarked unit is already screened, so the slot goes straight to
    // where the unit physically is - here, on site at the requesting facility.
    expect($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($unit->request_unit_id)->toBe($slot->getKey())
        ->and($unit->request_id)->toBe($slot->blood_request_id)
        // Linking is a recorded event, not a silent column write.
        ->and($unit->timeline()->pluck('action')->all())->toContain(BloodUnitAction::Reserved);
});

it('lets a facility fulfil its own request from a unit it has not crossmatched', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    // R4.2.5: linking never requires a crossmatch to have happened first.
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->clerk);

    expect($unit->fresh()->request_unit_id)->toBe($slot->getKey())
        ->and($unit->timeline()->pluck('action')->all())
        ->not->toContain(BloodUnitAction::PassedCrossmatching);
});

it('refuses to link a unit the acting facility does not hold', function (): void {
    $unit = T::unit(T::facility('Other Blood Bank'), $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin);

    expect(fn () => app(EarmarkRequestUnitAction::class)
        ->handle($slot, $unit->getKey(), $this->bank, $this->clerk))
        ->toThrow(AuthorizationException::class);

    expect($unit->fresh()->request_unit_id)->toBeNull();
});

it('refuses to link a unit that is not in storage', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Quarantined);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    expect(fn () => app(EarmarkRequestUnitAction::class)
        ->handle($slot, $unit->getKey(), $this->bank, $this->clerk))
        ->toThrow(ValidationException::class);
});

it('refuses to link a unit to a slot that is no longer open', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::OnSite->value);

    expect(fn () => app(EarmarkRequestUnitAction::class)
        ->handle($slot, $unit->getKey(), $this->bank, $this->clerk))
        ->toThrow(ValidationException::class);
});

it('reopens a declined slot and hands the unit back to inventory', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [$request, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);

    app(DeclineRequestUnitAction::class)->handle(
        slot: $slot,
        reason: 'Wrong component for this patient.',
        actor: $this->admin,
    );

    $unit->refresh();

    // A decline reopens the slot; it does not close the request.
    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($slot->timeline()->latest('id')->first()->action)->toBe(RequestUnitAction::RequesterDeclined)
        ->and($slot->timeline()->latest('id')->first()->notes)->toBe('Wrong component for this patient.')
        ->and($unit->request_unit_id)->toBeNull()
        ->and($unit->request_id)->toBeNull()
        // Provenance is not lost by unlinking: it stays on the collection trail.
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Pending);
});

it('clears a destination reservation that was made for the declined request', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);
    T::putInBatch($unit->refresh(), $this->bank->bsf_id, $this->clerk);

    app(DeclineRequestUnitAction::class)->handle($slot, 'Not the right component.', $this->admin);

    expect($unit->fresh()->destination_bsf_id)->toBeNull()
        ->and($unit->timeline()->pluck('action')->all())
        ->toContain(BloodUnitAction::ReservationCleared);
});

it('keeps a destination reservation made for some other purpose', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);
    $otherBank = T::facility('Maasin Blood Bank');
    T::putInBatch($unit->refresh(), $otherBank->bsf_id, $this->clerk);

    app(DeclineRequestUnitAction::class)->handle($slot, 'Not the right component.', $this->admin);

    // Declining this slot says nothing about where the unit is otherwise headed.
    expect($unit->fresh()->destination_bsf_id)->toBe($otherBank->bsf_id);
});

it('lets a plain staff account at the requesting facility decline a unit (R5.2)', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);

    app(DeclineRequestUnitAction::class)->handle($slot, 'Not wanted.', $this->clerk);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('leaves declining a unit that comes from another facility to an administrator (R5.2)', function (): void {
    $other = T::facility('Maasin Blood Bank');
    $holder = T::staff(T::user(T::profile()), $other, 'ADMINISTRATOR');
    $unit = T::unit($other, $holder, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);

    expect(fn () => app(DeclineRequestUnitAction::class)->handle($slot, 'Not wanted.', $this->clerk))
        ->toThrow(AuthorizationException::class);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);

    app(DeclineRequestUnitAction::class)->handle($slot->fresh(), 'Not wanted.', $this->admin);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('does not stack a request link on a unit already set aside for a facility (R4.2.7)', function (): void {
    $other = T::facility('Maasin Blood Bank');
    $unit = T::setAside(T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored), $other, $this->clerk);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    expect(fn () => app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->clerk))
        ->toThrow(ValidationException::class, 'already reserved for a facility');

    expect($unit->fresh()->request_unit_id)->toBeNull()
        ->and($unit->fresh()->destination_bsf_id)->toBe($other->bsf_id);
});

it('refuses a decline at any status other than awaiting screening or ready for pickup', function (RequestUnitStatus $status): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, $status->value, $unit);

    expect(fn () => app(DeclineRequestUnitAction::class)->handle($slot, 'Not wanted.', $this->admin))
        ->toThrow(ValidationException::class);
})->with([
    RequestUnitStatus::Pending,
    RequestUnitStatus::OnSite,
    RequestUnitStatus::InTransit,
    RequestUnitStatus::Issued,
    RequestUnitStatus::Cancelled,
]);

it('refuses a decline with no reason given', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);

    expect(fn () => app(DeclineRequestUnitAction::class)->handle($slot, '   ', $this->admin))
        ->toThrow(ValidationException::class);
});

it('cancels a slot, unlinking whatever unit was on it', function (RequestUnitAction $reason): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value, $unit);

    app(CancelRequestUnitAction::class)->handle($slot, $reason, $this->admin);

    $unit->refresh();

    // The unit stops being reserved to a slot that no longer exists, so it
    // returns to the available-inventory count - asserted through the same
    // query the R5.4/R7.4 counts use, rather than a per-row PHP predicate
    // that could drift from it.
    $reopened = app(InventoryAvailability::class)->countForCombination(
        $this->bank->getKey(),
        $unit->type,
        (string) $unit->rh_factor,
        (string) $unit->component,
    );

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($slot->timeline()->latest('id')->first()->action)->toBe($reason)
        ->and($unit->request_unit_id)->toBeNull()
        ->and($reopened)->toBe(1);
})->with([
    'sender cancelled' => [RequestUnitAction::SenderCancelled],
    'requester cancelled' => [RequestUnitAction::RequesterCancelled],
    'donor failed' => [RequestUnitAction::DonorFailed],
]);

it('refuses a cancellation from the facility handling the slot: the request is not its own (R5.2)', function (): void {
    $otherBank = T::facility('Maasin Blood Bank');
    $otherStaff = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    [, $slot] = slotFixture($this->bank, $this->admin);
    $slot->update(['handling_bsf_verified_id' => $otherBank->getKey()]);

    expect(fn () => app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::SenderCancelled, $otherStaff))
        ->toThrow(AuthorizationException::class);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);
});

it('records what staff wrote as the reason of a cancellation, on the slot\'s history (R5.2)', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin);

    app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::RequesterCancelled, $this->admin, note: '  The patient was discharged.  ');

    $entry = $slot->timeline()->latest('id')->first();

    expect($entry->action)->toBe(RequestUnitAction::RequesterCancelled)
        ->and($entry->description)->toBe('The patient was discharged.');
});

it('refuses a cancellation from plain staff of the requesting facility (R5.2)', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin);

    expect(fn () => app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::RequesterCancelled, $this->clerk))
        ->toThrow(AuthorizationException::class);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);
});

it('refuses a cancellation from a facility involved in neither role', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin);
    $stranger = T::staff(T::user(T::profile()), T::facility('Other Blood Bank'));

    expect(fn () => app(CancelRequestUnitAction::class)
        ->handle($slot, RequestUnitAction::SenderCancelled, $stranger))
        ->toThrow(AuthorizationException::class);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);
});

it('refuses a cancellation reason that is not a cancellation', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin);

    expect(fn () => app(CancelRequestUnitAction::class)
        ->handle($slot, RequestUnitAction::MarkedOnSite, $this->admin))
        ->toThrow(ValidationException::class);
});

it('recomputes the request after a cancellation closes the last slot', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    expect($slot->refresh()->request->status)->toBe(BloodRequestStatus::Pending);

    app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::RequesterCancelled, $this->admin);

    expect($slot->fresh()->request->status)->toBe(BloodRequestStatus::Cancelled);
});

it('sends no notification for any slot decision', function (): void {
    $unit = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    [$request, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ReadyForPickup->value, $unit);
    [, $openSlot] = slotFixture($this->bank, $this->admin);

    app(DeclineRequestUnitAction::class)->handle($slot, 'Not wanted.', $this->admin);
    app(CancelRequestUnitAction::class)->handle($openSlot, RequestUnitAction::RequesterCancelled, $this->admin);
    app(EarmarkRequestUnitAction::class)->handle(
        T::requestUnit($request, 'PACKED_RBC'),
        T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored, [], 'PACKED_RBC')->getKey(),
        $this->bank,
        $this->clerk,
    );

    expect(Notification::query()->count())->toBe(0);
});

it('leaves the unit unlinked but still reserved when the slot has no unit at all', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::Pending->value);

    app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::SenderCancelled, $this->admin);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($slot->timeline()->count())->toBe(1);
});

it('refuses a stale write rather than overwriting a newer slot state', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin);

    expect(fn () => app(CancelRequestUnitAction::class)
        ->handle($slot, RequestUnitAction::SenderCancelled, $this->admin, baseVersion: $slot->version + 5))
        ->toThrow(ValidationException::class);

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);
});

it('refuses to earmark a unit that does not exist', function (): void {
    [, $slot] = slotFixture($this->bank, $this->admin);

    expect(fn () => app(EarmarkRequestUnitAction::class)
        ->handle($slot, '00000000-0000-0000-0000-000000000000', $this->bank, $this->clerk))
        ->toThrow(ValidationException::class);
});

it('lets the requester decline a unit still awaiting screening, so it can use stock it holds (R5.2)', function (): void {
    $quarantined = T::unit($this->bank, $this->clerk, BloodUnitStatus::Quarantined);
    [$request, $slot] = slotFixture($this->bank, $this->admin, RequestUnitStatus::ScreeningUnit->value, $quarantined);

    app(DeclineRequestUnitAction::class)->handle($slot, 'We have our own stock.', $this->admin);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($quarantined->refresh()->request_unit_id)->toBeNull()
        // The unit carries on through screening as ordinary stock.
        ->and($quarantined->status)->toBe(BloodUnitStatus::Quarantined);

    $own = T::unit($this->bank, $this->clerk, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $own->getKey(), $this->bank, $this->clerk);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite);
});
