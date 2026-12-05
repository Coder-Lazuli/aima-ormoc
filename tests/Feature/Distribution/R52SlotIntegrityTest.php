<?php

use App\Actions\AliquotUnitAction;
use App\Actions\CancelRequestUnitAction;
use App\Actions\EarmarkRequestUnitAction;
use App\Actions\IssueBloodUnitAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| A unit and the slot it fills must never disagree: the link, the slot status
| and the unit's reservation move together or not at all.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Requesting Blood Bank');
    $this->peer = T::facility('Donating Blood Bank');
    $this->staff = T::staff(T::user(T::profile()), $this->bank);
    $this->peerStaff = T::staff(T::user(T::profile()), $this->peer);
    $this->admin = T::staff(T::user(T::profile()), $this->bank, 'ADMINISTRATOR');
});

it('refuses to clear the reservation of a unit linked to a slot, leaving slot and unit together (R4.2.7)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    expect(fn () => T::clearReservation($unit->refresh(), $this->staff, notes: 'Not needed.'))
        ->toThrow(ValidationException::class);

    expect($unit->refresh()->request_unit_id)->toBe($slot->getKey())
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('links a unit only to a request of exactly its blood type and Rh, whoever asks (R5.2)', function (string $component, string $unitType, string $unitRh, string $requestType, string $requestRh, bool $linked): void {
    $request = T::request($this->bank, $this->staff, $requestType, $requestRh);
    $slot = T::requestUnit($request, $component);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['type' => $unitType, 'rh_factor' => $unitRh], $component);

    $link = fn () => app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);

    if ($linked) {
        $link();
        expect($unit->refresh()->request_unit_id)->toBe($slot->getKey());

        return;
    }

    expect($link)->toThrow(ValidationException::class);
    expect($unit->refresh()->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
})->with([
    'whole blood, the same type and Rh' => ['WHOLE_BLOOD', 'A', 'POSITIVE', 'A', 'POSITIVE', true],
    'packed red cells, the same type and Rh' => ['PACKED_RBC', 'A', 'POSITIVE', 'A', 'POSITIVE', true],
    'platelets, the same type and Rh' => ['PLATELETS', 'A', 'POSITIVE', 'A', 'POSITIVE', true],
    'plasma, the same type and Rh' => ['FRESH_FROZEN_PLASMA', 'A', 'POSITIVE', 'A', 'POSITIVE', true],
    'packed red cells, another ABO group' => ['PACKED_RBC', 'O', 'NEGATIVE', 'A', 'POSITIVE', false],
    'packed red cells, another Rh' => ['PACKED_RBC', 'A', 'NEGATIVE', 'A', 'POSITIVE', false],
    'plasma, another Rh' => ['FRESH_FROZEN_PLASMA', 'A', 'NEGATIVE', 'A', 'POSITIVE', false],
    'platelets, another ABO group' => ['PLATELETS', 'B', 'POSITIVE', 'A', 'POSITIVE', false],
]);

it('links a unit only to a request unit asking for its component (R5.2)', function (string $slotComponent, string $unitComponent): void {
    $request = T::request($this->bank, $this->staff, 'A', 'POSITIVE');
    $slot = T::requestUnit($request, $slotComponent);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['type' => 'A', 'rh_factor' => 'POSITIVE'], $unitComponent);

    expect(fn () => app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff))
        ->toThrow(ValidationException::class);

    expect($unit->refresh()->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
})->with([
    'whole blood for a packed red cells slot' => ['PACKED_RBC', 'WHOLE_BLOOD'],
    'platelets for a plasma slot' => ['FRESH_FROZEN_PLASMA', 'PLATELETS'],
]);

it('leaves a slot with no handling facility once its unit is released from it (R5.2)', function (): void {
    $request = T::request($this->bank, $this->staff, 'A', 'POSITIVE', true);
    $slot = T::requestUnit($request, 'PACKED_RBC');
    $unit = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['type' => 'A', 'rh_factor' => 'POSITIVE'], 'PACKED_RBC');

    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->peer, $this->peerStaff);

    expect($slot->refresh()->handling_bsf_verified_id)->toBe($this->peer->getKey());

    app(ReleaseLinkedUnitAction::class)->handle($unit, 'Needed elsewhere.', $this->peerStaff);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($slot->handling_bsf_verified_id)->toBeNull();
});

it('still clears a destination-only reservation (R4.2.7)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $reserved = T::setAside($unit, $this->peer, $this->staff);

    $cleared = T::clearReservation($reserved, $this->staff, notes: 'Not needed.');

    expect($cleared->destination_bsf_id)->toBeNull()
        ->and($cleared->timeline()->pluck('action')->all())->toContain(BloodUnitAction::ReservationCleared);
});

it('refuses to cancel a slot that is already issued, leaving its unit and request alone (R5.1)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);
    app(RecordCrossmatchResultAction::class)->handle($unit->refresh(), $request->patient_id, 'PASSED', $this->staff);
    app(IssueBloodUnitAction::class)->handle($unit->refresh(), $this->staff);

    expect(fn () => app(CancelRequestUnitAction::class)->handle($slot->refresh(), RequestUnitAction::RequesterCancelled, $this->admin))
        ->toThrow(ValidationException::class);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Issued)
        ->and($unit->refresh()->request_unit_id)->toBe($slot->getKey())
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Done);
});

it('refuses to cancel a slot whose unit is in transit (R5.2)', function (): void {
    $request = T::request($this->bank, $this->staff, published: true);
    $slot = T::requestUnit($request);
    $unit = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->peer, $this->peerStaff);
    $reserved = $unit->refresh();
    app(TransferBloodUnitAction::class)->dispatch($reserved, $this->peerStaff);

    expect(fn () => app(CancelRequestUnitAction::class)->handle($slot->refresh(), RequestUnitAction::RequesterCancelled, $this->admin))
        ->toThrow(ValidationException::class);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::InTransit);
});

it('releases the slot when its linked unit expires (R4.2.8)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->bank, $this->staff);
    $unit->refresh()->update(['expiration' => now()->subHour()]);

    Artisan::call('blood-units:expire');

    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Pending);
});

it('leaves issued, unreturned, in-transit and out-of-system units alone when the clock passes their expiry (R4.2.8)', function (): void {
    $statuses = [
        BloodUnitStatus::Issued,
        BloodUnitStatus::IssuedUnreturned,
        BloodUnitStatus::InTransit,
        BloodUnitStatus::TransferredOutOfSystem,
    ];

    $units = collect($statuses)->map(fn (BloodUnitStatus $status) => T::unit($this->bank, $this->staff, $status, ['expiration' => now()->subHour()]));

    Artisan::call('blood-units:expire');

    foreach ($units as $index => $unit) {
        expect($unit->refresh()->status)->toBe($statuses[$index]);
    }
});

it('holds an expired unit for discard when it is received, whether in transit or re-entering (R4.2.7)', function (): void {
    $unit = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);
    $reserved = T::setAside($unit, $this->bank, $this->peerStaff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $this->peerStaff);
    $inTransit->update(['expiration' => now()->subDay()]);

    $received = app(ReceiveTransferredUnitAction::class)->handle($inTransit->fresh(), $this->bank, $this->staff);

    expect($received->status)->toBe(BloodUnitStatus::ToDiscard);
});

it('carries the screening result onto an aliquot of an already-screened unit (R4.2.3)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'malaria' => false, 'syphilis_tpha' => false, 'hbsag' => false, 'hiv_ag_ab' => false, 'anti_hcv' => false,
        'final_screened_at' => now()->subDay(), 'final_screened_by' => 'Lab Tech',
    ]);

    $aliquot = app(AliquotUnitAction::class)->handle(
        $unit,
        ['volume_ml' => 100],
        $this->staff,
    );

    expect($aliquot->final_screened_at)->not->toBeNull()
        ->and($aliquot->final_screened_by)->toBe('Lab Tech')
        ->and($aliquot->hbsag)->toBeFalse()
        ->and($aliquot->anti_hcv)->toBeFalse();
});
