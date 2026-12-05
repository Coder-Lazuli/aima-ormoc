<?php

use App\Actions\AliquotUnitAction;
use App\Actions\CancelRequestUnitAction;
use App\Actions\DeclineRequestUnitAction;
use App\Actions\DiscardBloodUnitAction;
use App\Actions\EarmarkRequestUnitAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\Notification;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.3, R4.2.7, R5.2 — the holder takes a linked unit back from its request whichever facility made it, a reserved
| unit is cleared or released before it is split, and the facility a unit was set aside for is told when the sending
| side ends that, by any route.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Sender', 'Staff')), $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Requesting Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Requester', 'Admin')), $this->peer, 'ADMINISTRATOR');
});

function withdrawnNotices(): int
{
    return Notification::query()->get()->filter(fn ($n): bool => $n->type()->value('code') === 'INCOMING_UNIT_WITHDRAWN')->count();
}

/** A stored unit at the sending bank earmarked to a slot of the peer's published request. */
function linkedToPeer(): array
{
    $request = T::request(test()->peer, test()->peerAdmin, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit(test()->bank, test()->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), test()->bank, test()->staff);
    Notification::query()->delete();

    return [$unit->refresh(), $slot->refresh(), $request];
}

it('lets the holder release a unit from its own facility\'s request, and the slot reopens (R4.2.7, R5.2)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite);

    $released = app(ReleaseLinkedUnitAction::class)->handle($unit->refresh(), 'Needed for another patient.', $this->staff);

    expect($released->request_unit_id)->toBeNull()
        ->and($released->request_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($request->refresh()->status->value)->toBe('PENDING')
        ->and(withdrawnNotices())->toBe(0);
});

it('lets the holder release a unit from another facility\'s request, clears its destination and tells that facility why (R4.2.7, R5.2)', function (): void {
    [$unit, $slot, $request] = linkedToPeer();

    expect($unit->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($slot->status)->toBe(RequestUnitStatus::ReadyForPickup);

    $released = app(ReleaseLinkedUnitAction::class)->handle($unit, 'Damaged in handling.', $this->staff);

    expect($released->destination_bsf_id)->toBeNull()
        ->and($released->request_unit_id)->toBeNull()
        ->and($released->status)->toBe(BloodUnitStatus::Stored)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($slot->timeline()->latest('id')->first()->action)->toBe(RequestUnitAction::UnitRejected)
        ->and(withdrawnNotices())->toBe(1)
        ->and(Notification::query()->first()->notification['message'])->toContain('Damaged in handling');
});

it('refuses a release from anyone but the holder, without a reason, and once the unit is in transit (R4.2.7, R5.2)', function (string $case): void {
    [$unit, $slot] = linkedToPeer();

    if ($case === 'in transit') {
        app(TransferBloodUnitAction::class)->dispatch($unit, $this->staff);
    }

    [$actor, $reason, $exception] = match ($case) {
        'a facility that does not hold it' => [$this->peerAdmin, 'Not yours.', AuthorizationException::class],
        'no reason' => [$this->staff, '   ', ValidationException::class],
        default => [$this->staff, 'Too late.', ValidationException::class],
    };

    expect(fn () => app(ReleaseLinkedUnitAction::class)->handle($unit->refresh(), $reason, $actor))->toThrow($exception);

    expect($unit->fresh()->request_unit_id)->toBe($slot->getKey());
})->with(['a facility that does not hold it', 'no reason', 'in transit']);

it('refuses to split a reserved unit until it is cleared or released, and says which (R4.2.3)', function (): void {
    $forFacility = T::setAside(T::unit($this->bank, $this->staff, BloodUnitStatus::Stored), $this->peer, $this->staff);

    expect(fn () => app(AliquotUnitAction::class)->handle($forFacility, ['volume_ml' => 50], $this->staff))
        ->toThrow(ValidationException::class, 'Release it from the batch');

    T::clearReservation($forFacility->refresh(), $this->staff, notes: 'Not needed.');

    expect(app(AliquotUnitAction::class)->handle($forFacility->refresh(), ['volume_ml' => 50], $this->staff)->derivation_type->value)->toBe('ALIQUOT');

    [$linked] = linkedToPeer();

    expect(fn () => app(AliquotUnitAction::class)->handle($linked, ['volume_ml' => 50], $this->staff))
        ->toThrow(ValidationException::class, 'Release it from the request');

    app(ReleaseLinkedUnitAction::class)->handle($linked->refresh(), 'To split it.', $this->staff);

    expect(app(AliquotUnitAction::class)->handle($linked->refresh(), ['volume_ml' => 50], $this->staff)->derivation_type->value)->toBe('ALIQUOT');
});

it('tells the facility a unit was set aside for when the sending side ends it, by any route (R4.2.7)', function (string $route): void {
    if ($route === 'clear reservation') {
        $unit = T::setAside(T::unit($this->bank, $this->staff, BloodUnitStatus::Stored), $this->peer, $this->staff);
        Notification::query()->delete();
        T::clearReservation($unit, $this->staff, notes: 'Not needed.');
    } elseif ($route === 'expiry of a reservation') {
        $unit = T::setAside(T::unit($this->bank, $this->staff, BloodUnitStatus::Stored), $this->peer, $this->staff);
        Notification::query()->delete();
        $unit->update(['expiration' => now()->subHour()]);
        Artisan::call('blood-units:expire');
        expect($unit->fresh()->destination_bsf_id)->toBeNull();
    } else {
        [$unit, $slot] = linkedToPeer();

        match ($route) {
            'expiry of a linked unit' => (function () use ($unit): void {
                $unit->update(['expiration' => now()->subHour()]);
                Artisan::call('blood-units:expire');
            })(),
            'discard of a linked unit' => app(DiscardBloodUnitAction::class)->handle($unit, $this->staff, 'Contaminated.'),
        };
    }

    expect(withdrawnNotices())->toBe(1);
})->with(['clear reservation', 'expiry of a reservation', 'expiry of a linked unit', 'discard of a linked unit']);

it('tells nobody when the facility itself ends the set-aside (R4.2.7)', function (string $route): void {
    [$unit, $slot] = linkedToPeer();

    match ($route) {
        'declines' => app(DeclineRequestUnitAction::class)->handle($slot, 'We found stock.', $this->peerAdmin),
        'cancels' => app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::RequesterCancelled, $this->peerAdmin),
    };

    expect(withdrawnNotices())->toBe(0);
})->with(['declines', 'cancels']);

it('releases a unit from an unverified facility\'s request by cancelling its slot, and the unit stops being set aside for that facility (R4.2.7, R5.2)', function (): void {
    $facility = T::unverifiedFacility();
    $request = T::request($this->bank, $this->staff, forUnverifiedFacility: $facility);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(BloodRequestSlotMatcher::class)->earmarkStoredUnit($slot, $unit, $this->bank, $this->staff);
    $unit->refresh();

    expect($unit->destination_bsf_id)->toBe($facility->bsf_id);

    $released = app(ReleaseLinkedUnitAction::class)->handle($unit, 'The patient no longer needs it.', $this->staff);

    expect($released->request_unit_id)->toBeNull()
        ->and($released->destination_bsf_id)->toBeNull()
        ->and($released->status)->toBe(BloodUnitStatus::Stored)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($request->refresh()->status->value)->toBe('CANCELLED')
        ->and(withdrawnNotices())->toBe(0);
});

it('keeps an optional note on the unit\'s entry when it is linked to a request slot (R5.2)', function (): void {
    $slot = T::requestUnit(T::request($this->peer, $this->peerAdmin, published: true), 'WHOLE_BLOOD');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff, notes: '  Closest expiry first.  ');

    expect($unit->fresh()->timeline()->where('action', BloodUnitAction::Reserved)->firstOrFail()->notes)->toBe('Closest expiry first.');
});
