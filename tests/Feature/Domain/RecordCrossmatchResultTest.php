<?php

use App\Actions\EarmarkRequestUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Services\BloodUnits\BloodUnitCrossmatch;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.5 — recording a crossmatch result.
|
| The result is a fact about a (unit, patient) pairing, so the row carries the
| patient id: it is what a later request for the same patient reuses (a pass) or
| is blocked by (a failure). The row also names the request of the patient's it
| was recorded against. Crossmatching never affects a unit's status or
| expiration. It is recorded by the facility holding the unit, for one of its own
| patients with an open request the unit fits - the unit linked to it or not.
*/

function crossmatchFixture(): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored);

    return [$bank, $staff, $unit];
}

/**
 * The only state a crossmatch can be recorded from: linked to the request, on
 * site at the requesting facility.
 *
 * @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: mixed}
 */
function linkedOnSite(array $unitOverrides = []): array
{
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey(), ...$unitOverrides]);

    return [$bank, $staff, $request, $slot, $unit->fresh()];
}

beforeEach(function (): void {
    T::seedReferenceData();
});

it('records a pass without touching the unit status or expiration', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();
    $expiration = $unit->expiration->toDateTimeString();

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    $unit->refresh();

    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->expiration->toDateTimeString())->toBe($expiration)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($unit->timeline()->pluck('action')->all())->toContain(BloodUnitAction::PassedCrossmatching);
});

it('names the patient, the request and the slot on the result row (R4.2.5)', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    $row = $unit->refresh()->timeline()->where('action', BloodUnitAction::PassedCrossmatching)->latest('id')->first();

    expect($row->patient_id)->toBe($request->patient_id)
        ->and($row->request_id)->toBe($request->getKey())
        ->and($row->request_unit_id)->toBe($slot->getKey());
});

it('unlinks the unit and reopens its slot when the crossmatch fails', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'FAILED', $staff);

    $unit->refresh();

    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->timeline()->pluck('action')->all())->toContain(BloodUnitAction::FailedCrossmatching);
});

it('keeps a destination reservation that was not made for this request', function (): void {
    $otherBank = T::facility('Other Blood Bank');
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();
    T::putInBatch($unit->refresh(), $otherBank->bsf_id, $staff);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'FAILED', $staff);

    // The failed crossmatch says nothing about where the unit is headed.
    expect($unit->refresh()->destination_bsf_id)->toBe($otherBank->bsf_id);
});

it('clears a destination reservation that was made for this request', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();
    T::putInBatch($unit->refresh(), $bank->bsf_id, $staff);

    app(RecordCrossmatchResultAction::class)->handle($unit->fresh(), $request->patient_id, 'FAILED', $staff);

    expect($unit->refresh()->destination_bsf_id)->toBeNull()
        ->and($unit->timeline()->pluck('action')->all())
        ->toContain(BloodUnitAction::ReservationCleared);
});

it('rejects a result that is neither passed nor failed', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();

    expect(fn () => app(RecordCrossmatchResultAction::class)
        ->handle($unit, $request->patient_id, 'INCONCLUSIVE', $staff))
        ->toThrow(ValidationException::class);
});

it('refuses to crossmatch a unit that is not stored', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();
    $unit->update(['status' => BloodUnitStatus::Quarantined]);

    expect(fn () => app(RecordCrossmatchResultAction::class)
        ->handle($unit->fresh(), $request->patient_id, 'PASSED', $staff))
        ->toThrow(ValidationException::class);
});

it('has no patient to crossmatch for a paper request, whose patient is only typed (R4.2.5, R5.2)', function (): void {
    // R5.2: that facility crossmatches off-system. The request has no patient on the list, so nothing can be chosen for it.
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff, forUnverifiedFacility: T::unverifiedFacility());

    expect($request->patient_id)->toBeNull()
        ->and(fn () => app(RecordCrossmatchResultAction::class)->handle($unit, 999999, 'PASSED', $staff))
        ->toThrow(ValidationException::class);

    expect($unit->refresh()->timeline()->count())->toBe(0);
});

it('crossmatches an unlinked unit for a patient with an open request of its own facility (R4.2.5)', function (): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    T::requestUnit($request);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    $row = $unit->refresh()->timeline()->latest('id')->first();

    // No slot to name: the result still governs a later link to any request of the patient.
    expect($row->action)->toBe(BloodUnitAction::PassedCrossmatching)
        ->and($row->patient_id)->toBe($request->patient_id)
        ->and($row->request_id)->toBe($request->getKey())
        ->and($row->request_unit_id)->toBeNull();
});

it('lets a unit linked for one patient be tested with another without touching its link (R4.2.5)', function (): void {
    [$bank, $staff, $request, $slot, $unit] = linkedOnSite();
    $other = T::request($bank, $staff);
    $otherSlot = T::requestUnit($other);

    app(RecordCrossmatchResultAction::class)->handle($unit, $other->patient_id, 'FAILED', $staff);

    // The failure belongs to the other patient: this unit stays linked, and both slots are exactly as they were.
    expect($unit->refresh()->request_unit_id)->toBe($slot->getKey())
        ->and($unit->request_id)->toBe($request->getKey())
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($otherSlot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->timeline()->latest('id')->first()->request_unit_id)->toBeNull();
});

it('blocks a later link to any request of a patient the unit failed, even a request made afterwards (R4.2.5)', function (): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'FAILED', $staff);

    // The same patient asks again, in a new request: the unit is still refused.
    $again = T::request($bank, $staff, patientId: $request->patient_id);
    $againSlot = T::requestUnit($again);

    expect(fn () => app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $bank, $staff))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(EarmarkRequestUnitAction::class)->handle($againSlot, $unit->getKey(), $bank, $staff))
        ->toThrow(ValidationException::class, 'failed crossmatching');
});

it('keeps a pass for the patient for every request of theirs, so a later request needs no new crossmatch (R4.2.5)', function (): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    T::requestUnit($request);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    $again = T::request($bank, $staff, patientId: $request->patient_id);
    $other = T::request($bank, $staff);

    $crossmatch = app(BloodUnitCrossmatch::class);

    expect($crossmatch->hasPassed($unit, $again->getKey()))->toBeTrue()
        ->and($crossmatch->hasPassed($unit, $other->getKey()))->toBeFalse();
});

it('refuses another facility\'s patient (R4.2.5)', function (): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $otherBank = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile()), $otherBank);
    $private = T::request($otherBank, $otherStaff);

    expect(fn () => app(RecordCrossmatchResultAction::class)->handle($unit, $private->patient_id, 'FAILED', $staff))
        ->toThrow(ValidationException::class);

    expect($unit->refresh()->timeline()->count())->toBe(0);
});

it('refuses a patient with no open request, or only one that is done or cancelled (R4.2.5)', function (): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    $request->update(['status' => BloodRequestStatus::Cancelled]);

    expect(fn () => app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff))
        ->toThrow(ValidationException::class, 'No open blood request');
});

it('refuses a patient whose open request is for another blood type than the unit (R4.2.5)', function (): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff, 'A', 'POSITIVE');
    T::requestUnit($request);

    expect(fn () => app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff))
        ->toThrow(ValidationException::class, 'blood type');

    expect($unit->timeline()->whereIn('action', [BloodUnitAction::PassedCrossmatching, BloodUnitAction::FailedCrossmatching])->count())->toBe(0);
});

it('refuses a patient whose request has no slot for the unit component, or only a cancelled one (R4.2.5)', function (string $slotComponent, string $status): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    T::requestUnit($request, $slotComponent, $status);

    expect(fn () => app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff))
        ->toThrow(ValidationException::class, 'slot for this unit');
})->with([
    'another component' => ['PLATELETS', 'PENDING'],
    'a cancelled slot' => ['WHOLE_BLOOD', 'CANCELLED'],
]);

it('records a result for a pair once, whichever it was (R4.2.5)', function (string $first, string $second): void {
    [$bank, $staff, $unit] = crossmatchFixture();
    $request = T::request($bank, $staff);
    T::requestUnit($request);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, $first, $staff);

    expect(fn () => app(RecordCrossmatchResultAction::class)->handle($unit->fresh(), $request->patient_id, $second, $staff))
        ->toThrow(ValidationException::class, 'Already crossmatched');
})->with([
    'a pass, then a pass' => ['PASSED', 'PASSED'],
    'a pass, then a fail' => ['PASSED', 'FAILED'],
    'a fail, then a pass' => ['FAILED', 'PASSED'],
]);

it('records a crossmatch result for every component (R4.2.5)', function (string $component): void {
    [$bank, $staff] = crossmatchFixture();
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, [], $component);
    $request = T::request($bank, $staff);
    T::requestUnit($request, $component);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    expect($unit->timeline()->where('action', BloodUnitAction::PassedCrossmatching)->exists())->toBeTrue();
})->with(['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA']);
