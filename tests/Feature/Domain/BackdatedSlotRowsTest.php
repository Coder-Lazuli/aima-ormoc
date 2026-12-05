<?php

use App\Actions\DiscardBloodUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Services\BloodUnits\BloodUnitExpiry;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.5-05 — a request slot's history rows, and the Reservation cleared row on the unit that goes with them, are
| dated when the event that caused them happened, not when it was recorded. Issue, return and failed screening
| are covered with their own actions; these are the others that release a linked slot.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile()), $this->bank, 'ADMINISTRATOR');
    $this->request = T::request($this->bank, $this->staff);
    $this->slot = T::requestUnit($this->request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);

    // Reserved for the requesting facility itself, so releasing the slot also clears that reservation.
    $this->unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'request_id' => $this->request->getKey(),
        'request_unit_id' => $this->slot->getKey(),
        'destination_bsf_id' => $this->bank->bsf_id,
        'collection' => now()->subDays(2),
    ]);
});

/** The release's two rows: the slot's Unit rejected and the unit's Reservation cleared. */
function releaseRows(object $test): array
{
    return [
        $test->slot->timeline()->where('action', RequestUnitAction::UnitRejected)->firstOrFail()->occured_at,
        $test->unit->timeline()->where('action', BloodUnitAction::ReservationCleared)->firstOrFail()->occured_at,
    ];
}

it('dates the release of a slot by a discard at the time the discard happened (R7.5)', function (): void {
    $at = now()->subHour()->startOfMinute();

    app(DiscardBloodUnitAction::class)->handle($this->unit, $this->staff, notes: 'Dropped.', occurredAt: $at->toDateTimeString());

    foreach (releaseRows($this) as $when) {
        expect($when->equalTo($at))->toBeTrue();
    }
});

it('dates the release of a slot by an expiry at the unit\'s expiration (R7.5)', function (): void {
    $expiration = now()->subHours(5)->startOfMinute();
    $this->unit->update(['expiration' => $expiration]);

    app(BloodUnitExpiry::class)->settle($this->unit->fresh());

    foreach (releaseRows($this) as $when) {
        expect($when->equalTo($expiration))->toBeTrue();
    }
});

it('dates the reservation cleared by a failed crossmatch at the time of the result (R7.5)', function (): void {
    $at = now()->subHours(3)->startOfMinute();

    app(RecordCrossmatchResultAction::class)->handle($this->unit, $this->request->patient_id, 'FAILED', $this->staff, occurredAt: $at->toDateTimeString());

    foreach (releaseRows($this) as $when) {
        expect($when->equalTo($at))->toBeTrue();
    }
});
