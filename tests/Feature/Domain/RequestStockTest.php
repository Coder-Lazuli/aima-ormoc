<?php

use App\Actions\LinkUnitsToRequestAction;
use App\Actions\PublishBloodRequestAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Services\BloodRequests\RequestActionReasons;
use App\Services\BloodRequests\RequestShape;
use App\Services\BloodUnits\RequestStock;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1 (drafted, B186) — a request is not published while its facility holds stock that could fill an open slot: exactly its blood type
| and Rh, of a component with a slot still open, stored, unreserved, unexpired, and not failed against the patient. One unit is enough.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Requesting Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
});

/** A request of this facility for A-, with a slot for each of these components. */
function stockRequest(object $test, array $components, string $type = 'A', string $rh = 'NEGATIVE')
{
    $request = T::request($test->bank, $test->staff, $type, $rh);

    foreach ($components as $component) {
        T::requestUnit($request, $component);
    }

    return $request;
}

function stockedUnit(object $test, string $component = 'PACKED_RBC', array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, ['type' => 'A', 'rh_factor' => 'NEGATIVE', ...$overrides], $component);
}

it('refuses to publish while a matching unit is in stock, naming what could fill the slots, on the button and on the action (R5.1)', function (): void {
    $request = stockRequest($this, ['PACKED_RBC', 'PACKED_RBC', 'PLATELETS']);
    stockedUnit($this, 'PACKED_RBC');

    $reason = RequestActionReasons::publish($request);

    expect($reason)->toContain('1 matching unit is in stock');

    expect(fn () => app(PublishBloodRequestAction::class)->handle($request, $this->staff))
        ->toThrow(ValidationException::class, $reason);

    expect($request->fresh()->published_at)->toBeNull();
});

it('does not count what could not fill a slot: another type, Rh or component, a unit still in screening, expired, set aside, failed against the patient, or another facility\'s (R5.1)', function (): void {
    $request = stockRequest($this, ['PACKED_RBC']);

    stockedUnit($this, 'PLATELETS');
    stockedUnit($this, 'PACKED_RBC', ['rh_factor' => 'POSITIVE']);
    stockedUnit($this, 'PACKED_RBC', ['type' => 'B']);
    stockedUnit($this, 'PACKED_RBC', status: BloodUnitStatus::Quarantined);
    stockedUnit($this, 'PACKED_RBC', ['expiration' => now()->subDay()]);
    stockedUnit($this, 'PACKED_RBC', ['destination_bsf_id' => T::facility('Receiving Blood Bank')->bsf_id]);

    $failed = stockedUnit($this, 'PACKED_RBC');
    BloodUnitTimeline::query()->create([
        'blood_id' => $failed->getKey(), 'request_id' => $request->getKey(), 'patient_id' => $request->patient_id, 'action' => BloodUnitAction::FailedCrossmatching,
        'bsf_verified_id_at_time' => $this->bank->getKey(), 'description' => 'Failed.', 'occured_at' => now(),
    ]);

    $other = T::facility('Other Blood Bank');
    T::unit($other, T::staff(T::user(T::profile('Other', 'Clerk')), $other, 'ADMINISTRATOR'), BloodUnitStatus::Stored, ['type' => 'A', 'rh_factor' => 'NEGATIVE'], 'PACKED_RBC');

    expect(RequestActionReasons::publish($request))->toBeNull();

    $published = app(PublishBloodRequestAction::class)->handle($request, $this->staff);

    expect($published->published_at)->not->toBeNull();
});

it('refuses on one unit whatever the slots still open, and allows once the unit is linked and none is left (R5.1)', function (): void {
    $request = stockRequest($this, ['PACKED_RBC', 'PACKED_RBC']);
    $unit = stockedUnit($this, 'PACKED_RBC');

    expect(RequestActionReasons::publish($request))->not->toBeNull();

    app(LinkUnitsToRequestAction::class)->handle($this->staff, $request, [$unit->getKey()]);

    // One slot is still open, and no unit of the facility's is left to fill it.
    expect(RequestActionReasons::publish($request->fresh()))->toBeNull()
        ->and(app(PublishBloodRequestAction::class)->handle($request->fresh(), $this->staff)->published_at)->not->toBeNull();
});

it('treats an emergency like any other request (R5.1)', function (): void {
    $request = stockRequest($this, ['PACKED_RBC']);
    $request->update(['is_emergency' => true]);
    stockedUnit($this, 'PACKED_RBC');

    expect(fn () => app(PublishBloodRequestAction::class)->handle($request->fresh(), $this->staff))->toThrow(ValidationException::class);
});

it('counts the units chosen for a request not made yet as filling their slots (R5.1)', function (): void {
    $shape = new RequestShape((int) $this->bank->getKey(), 'A', 'NEGATIVE', null, null, ['PACKED_RBC' => 1, 'PLATELETS' => 1]);
    $chosen = stockedUnit($this, 'PACKED_RBC');
    stockedUnit($this, 'PACKED_RBC');

    $stock = app(RequestStock::class);

    // Both are in stock and the one slot is not filled by none.
    expect($stock->publishRefusalFor($shape, []))->toContain('2 matching units are in stock')
        // The unit chosen takes the packed red cells slot: the other is not in the way of a slot that is gone.
        ->and($stock->publishRefusalFor($shape, [$chosen->getKey()]))->toBeNull();
});
