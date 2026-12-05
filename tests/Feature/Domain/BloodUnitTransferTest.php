<?php

use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\Notification;
use App\Models\NotificationAudience;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.7 — reserving, dispatching, and receiving a transferred unit.
|
| Custody stays with the sender throughout transit; kept_by_verified_bsf only
| ever moves on the receiver's confirmation. A failed delivery is therefore
| just the sender putting the unit back to STORED.
*/

function transferFixture(): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::screenedUnit($bank, $staff, BloodUnitStatus::Stored);

    return [$bank, $staff, $unit];
}

beforeEach(function (): void {
    T::seedReferenceData();
});

it('reserves a stored unit for another facility without changing its status', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);

    expect($reserved->status)->toBe(BloodUnitStatus::Stored)
        ->and($reserved->destination_bsf_id)->toBe($destination->bsf_id)
        ->and($reserved->timeline()->pluck('action')->all())->toContain(BloodUnitAction::Reserved);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a reservation for the facility that already holds the unit', function (): void {
    [$bank, $staff, $unit] = transferFixture();

    expect(fn () => T::setAside($unit, $bank, $staff))
        ->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to dispatch a unit that has no reservation', function (): void {
    [$bank, $staff, $unit] = transferFixture();

    expect(fn () => app(TransferBloodUnitAction::class)->dispatch($unit, $staff))
        ->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('keeps custody with the sender while the unit is in transit', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $staff);

    expect($inTransit->status)->toBe(BloodUnitStatus::InTransit)
        // Custody does not move until the receiver confirms.
        ->and($inTransit->kept_by_verified_bsf)->toBe($bank->getKey())
        ->and($inTransit->destination_bsf_id)->toBe($destination->bsf_id);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('moves custody only when the receiving facility confirms', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $staff);

    $receiver = T::staff(T::user(T::profile()), $destination);
    $received = app(ReceiveTransferredUnitAction::class)->handle($inTransit, $destination, $receiver);

    expect($received->status)->toBe(BloodUnitStatus::Stored)
        ->and($received->kept_by_verified_bsf)->toBe($destination->getKey());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a confirmation from anyone but the receiving facility', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $staff);

    expect(fn () => app(ReceiveTransferredUnitAction::class)->handle($inTransit, $destination, $staff))
        ->toThrow(AuthorizationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('asks for the non-reactive attestation when a unit that left quarantined re-enters, and then stores it (R4.2.9)', function (): void {
    [$bank, $staff] = transferFixture();
    $unit = T::unit($bank, $staff, BloodUnitStatus::TransferredOutOfSystem, ['kept_by_verified_bsf' => $bank->getKey()]);
    $receiverBank = T::facility('Taking Bank');
    $receiver = T::staff(T::user(T::profile('Taker', 'Staff')), $receiverBank);

    expect(fn () => app(ReceiveTransferredUnitAction::class)->handle($unit, $receiverBank, $receiver))
        ->toThrow(ValidationException::class);
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem);

    $stored = app(ReceiveTransferredUnitAction::class)->handle($unit, $receiverBank, $receiver, nonReactiveConfirmed: true);

    expect($stored->status)->toBe(BloodUnitStatus::Stored)
        ->and($stored->kept_by_verified_bsf)->toBe($receiverBank->getKey())
        ->and($stored->final_screened_at)->not->toBeNull()
        ->and($stored->hbsag)->toBeFalse()
        ->and($stored->hiv_ag_ab)->toBeFalse();
});

it('does not ask for the attestation again when a unit that was screened re-enters (R4.2.9)', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    $left = app(TransferBloodUnitAction::class)->dispatch(T::setAside($unit, $destination, $staff), $staff, leavesSystem: true);
    $receiver = T::staff(T::user(T::profile('Taker', 'Staff')), $destination);

    expect(app(ReceiveTransferredUnitAction::class)->handle($left, $destination, $receiver)->status)->toBe(BloodUnitStatus::Stored);
});

it('holds a unit back for discard when it re-enters past its expiration', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $left = app(TransferBloodUnitAction::class)->dispatch($reserved, $staff, leavesSystem: true);

    expect($left->status)->toBe(BloodUnitStatus::TransferredOutOfSystem);

    // Age the unit while it is out of the system.
    $left->update(['expiration' => now()->subDay()]);

    $receiver = T::staff(T::user(T::profile()), $destination);
    $received = app(ReceiveTransferredUnitAction::class)->handle($left->fresh(), $destination, $receiver);

    // R4.2.7: re-entry checks expiration automatically - a pure date
    // comparison, no staff judgment.
    expect($received->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($received->kept_by_verified_bsf)->toBe($destination->getKey());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('returns a failed delivery to stored without custody ever changing', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $staff);

    $returned = app(TransferBloodUnitAction::class)->returnToSender($inTransit, $staff);

    expect($returned->status)->toBe(BloodUnitStatus::Stored)
        ->and($returned->kept_by_verified_bsf)->toBe($bank->getKey());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('clears a reservation that goes away entirely', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $cleared = T::clearReservation($reserved, $staff, notes: 'Not needed.');

    expect($cleared->destination_bsf_id)->toBeNull()
        ->and($cleared->timeline()->pluck('action')->all())
        ->toContain(BloodUnitAction::ReservationCleared);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to clear a reservation that does not exist', function (): void {
    [$bank, $staff, $unit] = transferFixture();

    expect(fn () => T::clearReservation($unit, $staff, notes: 'Not needed.'))
        ->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('notifies the destination facility on a reservation that moves custody', function (): void {
    Notification::query()->delete();

    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    $destinationAdmin = T::staff(T::user(T::profile()), $destination, 'ADMINISTRATOR');

    T::setAside($unit, $destination, $staff);

    $audience = NotificationAudience::query()->get();

    expect($audience)->not->toBeEmpty()
        ->and($audience->pluck('user_id')->all())->toContain($destinationAdmin->user_id)
        ->and(Notification::query()->first()->type()->value('code'))->toBe('INCOMING_UNIT_RESERVED');
});

it('refuses a confirmation from a facility the unit was not sent to (R4.2.7)', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    $bystander = T::facility('Third Blood Bank');

    $reserved = T::setAside($unit, $destination, $staff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $staff);

    $stranger = T::staff(T::user(T::profile()), $bystander);

    expect(fn () => app(ReceiveTransferredUnitAction::class)->handle($inTransit, $bystander, $stranger))
        ->toThrow(AuthorizationException::class);

    expect($inTransit->fresh()->kept_by_verified_bsf)->toBe($bank->getKey());
});

it('keeps an optional note on the handoff and on a failed delivery, blank as none, and refuses an over-long one (R4.2.7)', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    $reserved = T::setAside($unit, $destination, $staff);

    expect(fn () => app(TransferBloodUnitAction::class)->dispatch($reserved, $staff, notes: str_repeat('x', 2001)))
        ->toThrow(ValidationException::class);

    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved->refresh(), $staff, notes: '  Courier: Ramon, in a cold box.  ');
    $handoff = $inTransit->timeline()->where('action', BloodUnitAction::Transferred)->firstOrFail();

    $returned = app(TransferBloodUnitAction::class)->returnToSender($inTransit, $staff, notes: '  Receiving fridge was down.  ');
    $back = $returned->timeline()->where('action', BloodUnitAction::Stored)->latest('id')->firstOrFail();

    expect($handoff->notes)->toBe('Courier: Ramon, in a cold box.')
        ->and($back->notes)->toBe('Receiving fridge was down.');

    $second = T::setAside(T::unit($bank, $staff, BloodUnitStatus::Stored), $destination, $staff);

    expect(app(TransferBloodUnitAction::class)->dispatch($second, $staff, notes: '   ')->timeline()->where('action', BloodUnitAction::Transferred)->firstOrFail()->notes)->toBeNull();
});

it('requires a note to clear a reservation, keeps it on the entry and gives it to the facility it is cleared from (R4.2.7)', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    T::staff(T::user(T::profile('Receiver', 'Staff')), $destination);
    $reserved = T::setAside($unit, $destination, $staff);
    Notification::query()->delete();

    foreach ([null, '   '] as $blank) {
        expect(fn () => T::clearReservation($reserved, $staff, notes: $blank))
            ->toThrow(ValidationException::class);
    }

    expect($reserved->fresh()->destination_bsf_id)->toBe($destination->bsf_id);

    $cleared = T::clearReservation($reserved->refresh(), $staff, notes: '  Reserved by mistake.  ');

    expect($cleared->timeline()->where('action', BloodUnitAction::ReservationCleared)->firstOrFail()->notes)->toBe('Reserved by mistake.')
        ->and(Notification::query()->firstOrFail()->notification['message'])->toContain('Reserved by mistake');
});

it('keeps an optional note on the receiving facility\'s confirmation of receipt (R4.2.7)', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    $receiver = T::staff(T::user(T::profile('Receiver', 'Staff')), $destination);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch(T::setAside($unit, $destination, $staff), $staff);

    $received = app(ReceiveTransferredUnitAction::class)->handle($inTransit, $destination, $receiver, notes: '  Arrived cold, box intact.  ');

    expect($received->timeline()->where('action', BloodUnitAction::Stored)->latest('id')->firstOrFail()->notes)->toBe('Arrived cold, box intact.');
});

it('refuses to reserve a unit for a suspended or decommissioned facility, and reserves nothing (R3.1)', function (string $status): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    DB::table('bsf_verified')->where('id', $destination->getKey())->update(['status' => $status]);

    expect(fn () => T::setAside($unit, $destination->refresh(), $staff))
        ->toThrow(ValidationException::class);

    expect($unit->fresh()->isReserved())->toBeFalse();
})->with(['SUSPENDED', 'DECOMMISSIONED']);

it('keeps a reservation made before the facility was suspended, and does not send the unit on its way (R3.1)', function (): void {
    [$bank, $staff, $unit] = transferFixture();
    $destination = T::facility('Other Blood Bank');
    T::setAside($unit, $destination, $staff);
    DB::table('bsf_verified')->where('id', $destination->getKey())->update(['status' => 'SUSPENDED']);

    expect($unit->fresh()->destination_bsf_id)->toBe($destination->bsf_id)
        ->and(fn () => app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $staff))
        ->toThrow(ValidationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);
});
