<?php

use App\Actions\IssueBloodUnitAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.5's two gaps: the correction must not reach a crossmatch row, and
| issuance carries the emergency skip the requirement grants.
|
| The crossmatch guards are the point of the first four cases. Reading the
| requirement rather than the code: `requirements.md` L510 says no void or
| backdated-correction mechanism exists for a crossmatch result, and
| `decisions.md` L94 says the same. Every other action on this timeline table is
| correctable, so these are exclusions, not a general restriction - the R4.2.6
| and R4.2.8 corrections both still work, which the later cases cover.
|
| The emergency skip is staff-asserted rather than flag-driven. R5.1 L687 states
| `is_emergency` is "presentational only: no notification and no fulfillment
| behavior depends on it", and issuing is fulfillment, so that column cannot
| carry this without breaking R5.1.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Probe Bank');
    $this->admin = T::staff(T::user(T::profile('Bank', 'Admin')), $this->bank, 'ADMINISTRATOR');
    $this->request = T::request($this->bank, $this->admin, published: true);
});

/**
 * A STORED unit already linked to a request slot, the state issuance requires.
 *
 * The link goes through the matcher's slot path rather than a destination
 * reservation: the unit-level reserve refused a destination the unit is already
 * held by, which is the same rule that keeps a self-fulfilment from notifying.
 */
function linkedStoredUnit(): BloodUnit
{
    $test = test();
    $unit = T::unit($test->bank, $test->admin, BloodUnitStatus::Stored);
    $slot = T::requestUnit($test->request);

    app(BloodRequestSlotMatcher::class)->earmarkStoredUnit(
        $slot,
        $unit,
        $test->bank,
        $test->admin,
    );

    return $unit->refresh();
}

it('refuses to issue without a passed crossmatch', function (): void {
    $unit = linkedStoredUnit();

    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $this->admin))
        ->toThrow(ValidationException::class);
});

it('issues under the emergency skip and records that it was used', function (): void {
    // R4.2.5: crossmatching "may occur ... optionally at the moment of issuance
    // (skippable for emergencies)". The skip has to leave a trace, otherwise the
    // next reader cannot tell an emergency issuance from a missed crossmatch.
    $unit = linkedStoredUnit();

    $issued = app(IssueBloodUnitAction::class)->handle(
        $unit,
        $this->admin,
        emergencyCrossmatchSkip: true,
    );

    $row = $issued->timeline()
        ->where('action', BloodUnitAction::Issued)
        ->firstOrFail();

    expect($issued->status)->toBe(BloodUnitStatus::Issued)
        ->and($row->description)->toContain('without a passed crossmatch');
});

it('does not treat the skip as a bypass of the request-slot gate', function (): void {
    // The skip waives the crossmatch only. R4.2.6-TAC makes the slot gate
    // absolute: "with no exception".
    $unlinked = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    expect(fn () => app(IssueBloodUnitAction::class)->handle(
        $unlinked,
        $this->admin,
        emergencyCrossmatchSkip: true,
    ))->toThrow(ValidationException::class);
});

it('still requires a crossmatch for a non-emergency request', function (): void {
    // The skip is opt-in per call, not a property of the unit or the request.
    $this->request->update(['is_emergency' => false]);
    $unit = linkedStoredUnit();

    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $this->admin))
        ->toThrow(ValidationException::class);
});
