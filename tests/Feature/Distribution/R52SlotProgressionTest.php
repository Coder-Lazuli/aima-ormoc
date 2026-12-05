<?php

use App\Actions\EarmarkRequestUnitAction;
use App\Actions\PublishBloodRequestAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Services\Donations\DonationTargetService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.2 — a slot's whole journey, asserted end to end.
|
| Every other R5.2 test drives one transition in isolation. This one walks a
| single slot the whole way, because the interesting claim is not "each hop
| works" but "the hops compose into READY_FOR_PICKUP -> IN_TRANSIT -> ON_SITE
| with nobody choosing a status" — the final hop in particular, confirmed
| receipt, had no test standing on it.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    // Two facilities: the requester, and the peer whose stock satisfies it.
    $this->requester = T::facility('Requesting Blood Bank');
    $this->peer = T::facility('Donating Blood Bank');
    $this->requesterStaff = T::staff(T::user(T::profile()), $this->requester);
    $this->peerStaff = T::staff(T::user(T::profile()), $this->peer);
});

it('puts a self-fulfilled slot straight on site, and the crossmatch follows the link (R5.2, R4.2.5)', function (): void {
    // R5.2-AC4: "the slot IS (or moves directly to) ON_SITE". An earmarked unit is
    // already STORED at the requesting facility, so the slot lands where the
    // unit physically is. The crossmatch comes afterwards and a pass keeps it
    // there.
    $request = T::request($this->requester, $this->requesterStaff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->requester, $this->requesterStaff, BloodUnitStatus::Stored);

    app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->requester, $this->requesterStaff);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($slot->timeline()->pluck('action')->all())->not->toContain(RequestUnitAction::SentForTransit);

    app(RecordCrossmatchResultAction::class)->handle($unit->refresh(), $request->patient_id, 'PASSED', $this->requesterStaff);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('refuses to earmark a unit that is already linked to a slot (R5.2)', function (): void {
    $request = T::request($this->requester, $this->requesterStaff);
    $first = T::requestUnit($request, 'WHOLE_BLOOD');
    $second = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->requester, $this->requesterStaff, BloodUnitStatus::Stored);

    app(EarmarkRequestUnitAction::class)->handle($first, $unit->getKey(), $this->requester, $this->requesterStaff);

    expect(fn () => app(EarmarkRequestUnitAction::class)->handle($second, $unit->getKey(), $this->requester, $this->requesterStaff))
        ->toThrow(ValidationException::class);

    expect($unit->refresh()->request_unit_id)->toBe($first->getKey())
        ->and($second->refresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('links no unit to a request of a suspended facility, and offers it for no donation (R3.1)', function (): void {
    $request = T::request($this->requester, $this->requesterStaff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);
    DB::table('bsf_verified')->where('id', $this->requester->getKey())->update(['status' => 'SUSPENDED']);

    expect(fn () => app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $this->peer, $this->peerStaff))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(DonationTargetService::class)->assertRequestTargetable($request->refresh(), $this->peer))
        ->toThrow(ValidationException::class);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->refresh()->request_unit_id)->toBeNull();
});

it('clears the destination once a general-inventory transfer is received (R4.2.7)', function (): void {
    $unit = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);

    $reserved = T::setAside($unit, $this->requester, $this->peerStaff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $this->peerStaff);
    $received = app(ReceiveTransferredUnitAction::class)->handle($inTransit, $this->requester, $this->requesterStaff);

    // Left set, the unit would count as reserved at its own facility forever and
    // drop out of the "genuinely available" count (R4.2.2, R5.4).
    expect($received->destination_bsf_id)->toBeNull()
        ->and($received->kept_by_verified_bsf)->toBe($this->requester->getKey());
});

it('carries a peer-supplied unit through transit to on site on confirmed receipt', function (): void {
    // The final hop R5.2-AC5 names. Until the receiver confirms, the unit is
    // still physically at the peer however much the paperwork says.
    $request = T::request($this->requester, $this->requesterStaff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    $unit = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);

    // R7.4: a published request is linkable network-wide, which is what lets the
    // peer's own stock satisfy a slot the peer does not own.
    app(PublishBloodRequestAction::class)->handle($request, $this->requesterStaff);

    expect($slot->status)->toBe(RequestUnitStatus::Pending)
        ->and($slot->assignedBloodUnit()->exists())->toBeFalse();

    // An earmarked unit is already screened and sits at another facility, so
    // the slot goes straight to READY_FOR_PICKUP (R5.2). There is no "donation
    // in progress" status to pass through - the only writer is the derivation.
    app(EarmarkRequestUnitAction::class)->handle(
        $slot,
        $unit->getKey(),
        $this->peer,
        $this->peerStaff,
    );

    // R4.2.7: the earmark itself sets the unit aside for the requesting facility, so the courier handoff needs no
    // separate reservation step.
    expect($slot->refresh()->status)->toBe(RequestUnitStatus::ReadyForPickup)
        ->and($unit->refresh()->request_unit_id)->toBe($slot->getKey())
        ->and($unit->destination_bsf_id)->toBe($this->requester->bsf_id);

    // Courier handoff moves it to IN_TRANSIT; custody stays with the sender.
    $reserved = $unit->fresh();
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($reserved, $this->peerStaff);

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::InTransit)
        ->and($inTransit->kept_by_verified_bsf)->toBe($this->peer->getKey());

    $received = app(ReceiveTransferredUnitAction::class)->handle(
        $inTransit->fresh(),
        $this->requester,
        $this->requesterStaff,
    );

    expect($received->kept_by_verified_bsf)->toBe($this->requester->getKey())
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($slot->timeline()->pluck('action')->all())->toBe([
            RequestUnitAction::ScreeningUnit,
            RequestUnitAction::MarkedReadyForPickup,
            RequestUnitAction::SentForTransit,
            RequestUnitAction::MarkedOnSite,
        ]);
});

it('never exposes a slot status for staff to set directly', function (): void {
    // R5.2's "derived, never staff-editable" is a structural claim, so it is
    // asserted structurally: every status the enum can hold is reachable from
    // some recorded action, so no status exists that only a hand-picked value
    // could put a slot into.
    // B68: an event of the request itself moves no slot.
    $fromAction = collect(RequestUnitAction::cases())
        ->reject(fn (RequestUnitAction $action): bool => $action->isRequestLevel())
        ->map(fn (RequestUnitAction $action): RequestUnitStatus => RequestUnitStatus::forAction($action))
        ->push(RequestUnitStatus::TransferredOutOfSys)
        ->unique(fn (RequestUnitStatus $status): string => $status->value)
        ->map(fn (RequestUnitStatus $status): string => $status->value)
        ->sort()
        ->values()
        ->all();

    $declared = collect(RequestUnitStatus::cases())
        ->map(fn (RequestUnitStatus $status): string => $status->value)
        ->sort()
        ->values()
        ->all();

    expect($declared)->toBe($fromAction);
});
