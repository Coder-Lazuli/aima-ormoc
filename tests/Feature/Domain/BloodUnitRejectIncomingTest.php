<?php

use App\Actions\DiscardBloodUnitAction;
use App\Actions\EarmarkRequestUnitAction;
use App\Actions\RejectIncomingUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use App\Models\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.7 — the facility a unit is set aside for can refuse it before any courier is sent. The courier is usually the
| receiver's own, so the refusal has to come before the sender hands anything over. An administrator of the receiving
| facility only, with a reason; the unit is free stock again and the sender is told why.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Sender', 'Staff')), $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Receiver', 'Admin')), $this->peer, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Receiver', 'Plain')), $this->peer, 'STAFF');
});

function setAsideForPeer(): BloodUnit
{
    $unit = T::unit(test()->bank, test()->staff, BloodUnitStatus::Stored);

    return T::setAside($unit, test()->peer, test()->staff);
}

it('lets an administrator of the receiving facility reject a reserved unit with a reason, and tells the sender (R4.2.7)', function (): void {
    $unit = setAsideForPeer();
    Notification::query()->delete();

    $rejected = app(RejectIncomingUnitAction::class)->handle($unit, '  We have no room.  ', $this->peerAdmin);

    $entry = $rejected->timeline()->where('action', BloodUnitAction::ReservationCleared)->firstOrFail();
    $notice = Notification::query()->firstOrFail();

    expect($rejected->destination_bsf_id)->toBeNull()
        ->and($rejected->status)->toBe(BloodUnitStatus::Stored)
        ->and($rejected->isReserved())->toBeFalse()
        ->and($entry->notes)->toBe('We have no room.')
        ->and($entry->bsf_verified_id_at_time)->toBe($this->bank->getKey())
        ->and(Notification::query()->count())->toBe(1)
        ->and($notice->type()->value('code'))->toBe('INCOMING_UNIT_REJECTED')
        ->and($notice->notification['message'])->toContain('We have no room.');
});

it('refuses a rejection from anyone but an administrator of the facility the unit is set aside for, or without a reason, or once a courier has it (R4.2.7)', function (string $case): void {
    $unit = setAsideForPeer();
    $stranger = T::staff(T::user(T::profile('Stranger', 'Admin')), T::facility('Third Blood Bank'), 'ADMINISTRATOR');

    [$actor, $reason, $exception] = match ($case) {
        'plain staff of the receiver' => [$this->peerStaff, 'No room.', AuthorizationException::class],
        'an administrator of another facility' => [$stranger, 'No room.', AuthorizationException::class],
        'the sender' => [$this->staff, 'Changed my mind.', AuthorizationException::class],
        'no reason' => [$this->peerAdmin, '   ', ValidationException::class],
        'a unit a courier already has' => [$this->peerAdmin, 'Too late.', ValidationException::class],
    };

    if ($case === 'a unit a courier already has') {
        app(TransferBloodUnitAction::class)->dispatch($unit->refresh(), $this->staff);
    }

    expect(fn () => app(RejectIncomingUnitAction::class)->handle($unit->refresh(), $reason, $actor))
        ->toThrow($exception);

    expect($unit->fresh()->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($unit->fresh()->timeline()->where('action', BloodUnitAction::ReservationCleared)->exists())->toBeFalse();
})->with([
    'plain staff of the receiver',
    'an administrator of another facility',
    'the sender',
    'no reason',
    'a unit a courier already has',
]);

it('releases the slot of the receiver\'s own request when it rejects the unit earmarked to it, and tells the holder (R4.2.7, R5.2)', function (): void {
    $request = T::request($this->peer, $this->peerAdmin, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    Notification::query()->delete();

    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    // The earmark sets the unit aside for the requesting facility and tells it a unit is coming.
    expect($unit->refresh()->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::ReadyForPickup)
        ->and(Notification::query()->count())->toBe(1);

    app(RejectIncomingUnitAction::class)->handle($unit, 'We found stock of our own.', $this->peerAdmin);

    expect($unit->refresh()->destination_bsf_id)->toBeNull()
        ->and($unit->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and(Notification::query()->count())->toBe(2)
        ->and(Notification::query()->latest('id')->first()->type()->value('code'))->toBe('INCOMING_UNIT_REJECTED');
});

it('sets no destination and sends no notice for an earmark to the holder\'s own request (R4.2.7)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    Notification::query()->delete();

    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    expect($unit->refresh()->destination_bsf_id)->toBeNull()
        ->and(Notification::query()->count())->toBe(0);
});

it('refuses to reserve a unit already linked to a request slot for a facility from the stock (R4.2.7)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    expect(fn () => T::setAside($unit->refresh(), $this->peer, $this->staff))
        ->toThrow(ValidationException::class);

    expect($unit->fresh()->destination_bsf_id)->toBeNull();
});

it('still discards a unit set aside for another facility\'s request, releasing the slot (R4.2.8)', function (): void {
    $request = T::request($this->peer, $this->peerAdmin, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    $discarded = app(DiscardBloodUnitAction::class)->handle($unit->refresh(), $this->staff, 'Contaminated.');

    expect($discarded->status)->toBe(BloodUnitStatus::Discarded)
        ->and($discarded->destination_bsf_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
});
