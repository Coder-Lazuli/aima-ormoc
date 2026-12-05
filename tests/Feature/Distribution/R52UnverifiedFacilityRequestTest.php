<?php

use App\Actions\EarmarkRequestUnitAction;
use App\Actions\EarmarkUnverifiedFacilityRequestAction;
use App\Actions\EditBloodRequestAction;
use App\Actions\PublishBloodRequestAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\StartDonationAttemptAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BsfUnverified;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.2 - a request on behalf of an unverified facility's patient.
|
| A separate, exclusive fulfillment mode. The paper request exists only on
| paper until one of exactly two things transcribes it: a donor walking in to
| give toward it, or staff earmarking stock they already hold. Those are the
| only two paths, they are never mixed, and nothing else can ever resolve the
| request.
|
| The terminal outcome is TRANSFERRED_OUT_OF_SYS rather than ISSUED, because the
| unit leaves the verified network and the unverified facility does its own
| crossmatching off-system.
*/

/** The paper request as the collecting facility transcribes it. */
function paperRequest(BsfUnverified $unverified, array $overrides = []): array
{
    return array_merge([
        'from_unverified_bsf_id' => $unverified->getKey(),
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'is_emergency' => false,
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ], $overrides);
}

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
    $this->unverified = T::unverifiedFacility();
});

it('creates the request and its slots at intake and binds the attempt to it', function (): void {
    $donor = T::donor(T::profile('Donor', 'One'));

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $this->bank,
        actor: $this->staff,
        unverifiedRequest: paperRequest($this->unverified),
    );

    $request = BloodRequest::query()->sole();

    // R4.1-EX2: the rows exist in the same intake transaction, and R4.1's rule
    // that an attempt binds to a request as a whole is unchanged by who the
    // request is for.
    expect($request->from_unverified_bsf_id)->toBe($this->unverified->getKey())
        ->and($request->from_verified_bsf_id)->toBe($this->bank->getKey())
        ->and($request->status)->toBe(BloodRequestStatus::Pending)
        ->and($request->units()->pluck('status')->all())->toBe([RequestUnitStatus::Pending])
        ->and($attempt->request_id)->toBe($request->getKey());
});

it('refuses a paper request that is not one whole-blood unit or one unit of each processed component', function (array $slots): void {
    // R5.2: the paper names "one WHOLE_BLOOD slot, or one slot per needed processed component, up to 3". Anything
    // else could only produce slots that are cancelled on resolution.
    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor', 'Two')),
        bloodBank: $this->bank,
        actor: $this->staff,
        unverifiedRequest: paperRequest($this->unverified, ['slots' => $slots]),
    ))->toThrow(ValidationException::class);

    // Nothing survives a refused intake: no request, and no attempt either.
    expect(BloodRequest::query()->count())->toBe(0)
        ->and(DonationAttempt::query()->count())->toBe(0);
})->with([
    'four whole-blood units' => [[['component' => 'WHOLE_BLOOD', 'quantity' => 4]]],
    'two units of a component' => [[['component' => 'PACKED_RBC', 'quantity' => 2]]],
    'a component listed twice' => [[['component' => 'PLATELETS', 'quantity' => 1], ['component' => 'PLATELETS', 'quantity' => 1]]],
    'whole blood with a component' => [[['component' => 'WHOLE_BLOOD', 'quantity' => 1], ['component' => 'PLATELETS', 'quantity' => 1]]],
]);

it('accepts a paper request for one whole-blood unit, or for up to three processed components', function (array $slots): void {
    app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor', 'Three')),
        bloodBank: $this->bank,
        actor: $this->staff,
        unverifiedRequest: paperRequest($this->unverified, ['slots' => $slots]),
    );

    expect(BloodRequest::query()->sole()->units()->count())->toBe(count($slots));
})->with([
    'whole blood' => [[['component' => 'WHOLE_BLOOD', 'quantity' => 1]]],
    'all three components' => [[['component' => 'PACKED_RBC', 'quantity' => 1], ['component' => 'PLATELETS', 'quantity' => 1], ['component' => 'FRESH_FROZEN_PLASMA', 'quantity' => 1]]],
]);

it('refuses an attempt aimed at both a paper request and walk-in inventory', function (): void {
    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor', 'Three')),
        bloodBank: $this->bank,
        actor: $this->staff,
        walkinIntendedBsfId: T::sourceFacility()->getKey(),
        unverifiedRequest: paperRequest($this->unverified),
    ))->toThrow(ValidationException::class);

    expect(BloodRequest::query()->count())->toBe(0)
        ->and(DonationAttempt::query()->count())->toBe(0);
});

it('never publishes an unverified-facility request', function (): void {
    $request = T::request($this->bank, $this->staff, forUnverifiedFacility: $this->unverified);
    T::requestUnit($request);

    // R5.1-EX9: structurally impossible, not merely discouraged.
    expect(fn () => app(PublishBloodRequestAction::class)->handle($request, $this->staff))
        ->toThrow(ValidationException::class);

    expect($request->fresh()->published_at)->toBeNull();
});

it('creates one request and one slot, linked to the chosen unit, atomically', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified),
        $unit->getKey(),
        $this->bank,
        $this->staff,
    );

    $slot = $request->units()->sole();

    expect($request->from_unverified_bsf_id)->toBe($this->unverified->getKey())
        ->and($slot->status)->toBe(RequestUnitStatus::ReadyForPickup)
        ->and($unit->refresh()->request_unit_id)->toBe($slot->getKey())
        ->and($unit->request_id)->toBe($request->getKey())
        // R5.2: the unit is already screened, so the slot resolves to awaiting
        // dispatch rather than sitting at SCREENING_UNIT forever.
        ->and($slot->timeline()->pluck('action')->map(fn ($action) => $action->value)->all())
        ->toBe([
            RequestUnitAction::RequestMade->value,
            RequestUnitAction::ScreeningUnit->value,
            RequestUnitAction::MarkedReadyForPickup->value,
        ]);
});

it('reserves the earmarked unit for the unverified facility, which no BsfVerified can express', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified),
        $unit->getKey(),
        $this->bank,
        $this->staff,
    );

    // Without this, dispatch would refuse the unit for having no destination -
    // and the unit-level reserve could not fix it, because a bsf_unverified row
    // has no bsf_verified counterpart to pass.
    expect($unit->fresh()->destination_bsf_id)->toBe($this->unverified->bsf_id);
});

it('cancels the slot and the request, and frees the unit, when the unit is released from a paper request (R5.2, R4.2.7)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(paperRequest($this->unverified), $unit->getKey(), $this->bank, $this->staff);

    $released = app(ReleaseLinkedUnitAction::class)->handle($unit->refresh(), 'Needed for another patient.', $this->staff);

    // Nothing else can fill the slot, so it is cancelled rather than reopened, and with it the request.
    expect($request->units()->sole()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled)
        ->and($released->request_id)->toBeNull()
        ->and($released->destination_bsf_id)->toBeNull()
        ->and($released->status)->toBe(BloodUnitStatus::Stored);
});

it('refuses a second unit being linked to the same unverified request', function (): void {
    $first = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified),
        $first->getKey(),
        $this->bank,
        $this->staff,
    );

    // R5.2: exclusive to the one earmark that created it. Refused as a domain
    // decision, not merely hidden in the UI.
    expect(fn () => app(EarmarkRequestUnitAction::class)->handle(
        $request->units()->sole(),
        T::unit($this->bank, $this->staff, BloodUnitStatus::Stored)->getKey(),
        $this->bank,
        $this->staff,
    ))->toThrow(AuthorizationException::class);

    expect($first->fresh()->request_unit_id)->toBe($request->units()->sole()->getKey());
});

it('refuses an earmark whose slot names a component the unit is not', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    expect(fn () => app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified, ['slots' => [['component' => 'PLATELETS', 'quantity' => 1]]]),
        $unit->getKey(),
        $this->bank,
        $this->staff,
    ))->toThrow(ValidationException::class);

    expect(BloodRequest::query()->count())->toBe(0);
});

it('advances a dispatched slot straight to TRANSFERRED_OUT_OF_SYS and completes the request', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified),
        $unit->getKey(),
        $this->bank,
        $this->staff,
    );

    $left = app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff, leavesSystem: true);

    $slot = $request->units()->sole();

    // R5.2-AC11: no IN_TRANSIT and no ON_SITE for this mode - the unit never
    // arrives on-system. R5.2-TAC8: every non-cancelled slot at
    // TRANSFERRED_OUT_OF_SYS means DONE.
    expect($left->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::TransferredOutOfSys)
        ->and($slot->timeline()->latest('id')->first()->action)->toBe(RequestUnitAction::SentForTransit)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Done);
});

it('advances a dispatched slot of a standard request to IN_TRANSIT', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::ReadyForPickup->value);
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
        'destination_bsf_id' => T::sourceFacility('Peer Bank')->getKey(),
    ]);

    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff);

    // The same dispatch event, the ordinary outcome: SENT_FOR_TRANSIT is one
    // shared action and the divergence is carried by the resulting status.
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::InTransit)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::InTransit)
        // The unit is on its way, not yet at the requester: the unit is assigned, nothing more is needed (R5.1).
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::UnitsAssigned);
});

it('leaves no slot behind when a plain cross-facility transfer has no request', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'destination_bsf_id' => T::sourceFacility('Peer Bank')->getKey(),
    ]);

    app(TransferBloodUnitAction::class)->dispatch($unit, $this->staff);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::InTransit);
});

it('reverts a returned unverified slot to READY_FOR_PICKUP', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified),
        $unit->getKey(),
        $this->bank,
        $this->staff,
    );

    $left = app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff, leavesSystem: true);

    // Re-enters through a completely different verified facility, which is the
    // path R4.2.7 describes; the original destination need not be involved.
    $peer = T::facility('Other Blood Bank');
    $peerStaff = T::staff(T::user(T::profile('Peer', 'Clerk')), $peer);

    $returned = app(ReceiveTransferredUnitAction::class)->handle($left->fresh(), $peer, $peerStaff);

    expect($returned->status)->toBe(BloodUnitStatus::Stored)
        ->and($request->units()->sole()->refresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);
});

it('cancels the slot when a returned unverified unit is past its expiration', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(
        paperRequest($this->unverified),
        $unit->getKey(),
        $this->bank,
        $this->staff,
    );

    $left = app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->staff, leavesSystem: true);

    // Expires while it is out of the system, so it re-enters held for discard.
    $left->update(['expiration' => now()->subDay()]);

    $peer = T::facility('Other Blood Bank');
    $peerStaff = T::staff(T::user(T::profile('Peer', 'Two')), $peer);

    $returned = app(ReceiveTransferredUnitAction::class)->handle($left->fresh(), $peer, $peerStaff);

    $slot = $request->units()->sole();

    // R5.2-EX11 offers "reverts to READY_FOR_PICKUP or is cancelled". A unit
    // held for discard can satisfy nothing, and exclusivity means nothing else
    // can, so the slot closes rather than pointing at a dead unit.
    expect($returned->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($returned->request_unit_id)->toBeNull()
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('keeps a paper request physician as typed text on the request, and does not add them to the personnel list (R5.1, R5.2)', function (): void {
    app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor', 'One')),
        bloodBank: $this->bank,
        actor: $this->staff,
        unverifiedRequest: paperRequest($this->unverified, ['physician' => '  Dr.  Outside   Doctor ']),
    );

    $request = BloodRequest::query()->sole();

    expect($request->physician)->toBe('DR. OUTSIDE DOCTOR')
        ->and($request->physician_personnel_id)->toBeNull()
        ->and(FacilityPersonnel::query()->where('name', 'DR. OUTSIDE DOCTOR')->exists())->toBeFalse();
});

it('refuses a paper request with no physician, and starts nothing (R5.1, R5.2)', function (string $blank): void {
    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor', 'One')),
        bloodBank: $this->bank,
        actor: $this->staff,
        unverifiedRequest: paperRequest($this->unverified, ['physician' => $blank]),
    ))->toThrow(ValidationException::class);

    expect(BloodRequest::query()->count())->toBe(0)
        ->and(DonationAttempt::query()->count())->toBe(0);
})->with(['empty' => '', 'spaces' => '   ']);

it('corrects a paper request physician as typed text, still off the personnel list (R5.1, R5.2)', function (): void {
    app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor', 'One')),
        bloodBank: $this->bank,
        actor: $this->staff,
        unverifiedRequest: paperRequest($this->unverified),
    );
    $request = BloodRequest::query()->sole();

    app(EditBloodRequestAction::class)->handle($request, $this->staff, ['physician' => 'Dr. Corrected Name']);

    expect($request->refresh()->physician)->toBe('DR. CORRECTED NAME')
        ->and($request->physician_personnel_id)->toBeNull()
        ->and(FacilityPersonnel::query()->where('name', 'DR. CORRECTED NAME')->exists())->toBeFalse();
});
