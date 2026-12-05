<?php

use App\Actions\AliquotUnitAction;
use App\Actions\DiscardBloodUnitAction;
use App\Actions\IssueBloodUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Actions\RecordScreeningResultAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2 (drafted) — when a step of a unit's life happened.
|
| Every step takes a stated time, as a donation attempt's steps do: never in the future and
| never before the unit's previous event. Record processing has its own test beside its action.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

/** A unit waiting on a request slot at this facility, for the steps that need one. */
function unitOnASlot($bank, $staff): array
{
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ]);

    return [$unit, $request];
}

it('records each step at the time staff state (R4.2)', function (string $step): void {
    $stated = now()->subHours(3)->startOfMinute();
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    [$unit, $action] = match ($step) {
        'screening' => (function () use ($bank, $staff, $stated) {
            $unit = T::unit($bank, $staff, BloodUnitStatus::Quarantined);
            app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED', 'occurred_at' => $stated->toDateTimeString()], $staff);

            return [$unit, BloodUnitAction::PassedScreening];
        })(),
        'aliquot' => (function () use ($bank, $staff, $stated) {
            $unit = T::unit($bank, $staff, BloodUnitStatus::Stored);
            app(AliquotUnitAction::class)->handle($unit, ['volume_ml' => 100, 'occurred_at' => $stated->toDateTimeString()], $staff);

            return [$unit, BloodUnitAction::Aliquoted];
        })(),
        'discard' => (function () use ($bank, $staff, $stated) {
            $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);
            app(DiscardBloodUnitAction::class)->handle($unit, $staff, occurredAt: $stated->toDateTimeString());

            return [$unit, BloodUnitAction::Discarded];
        })(),
        'crossmatch' => (function () use ($bank, $staff, $stated) {
            [$unit, $request] = unitOnASlot($bank, $staff);
            app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff, occurredAt: $stated->toDateTimeString());

            return [$unit, BloodUnitAction::PassedCrossmatching];
        })(),
        'issue' => (function () use ($bank, $staff, $stated) {
            [$unit, $request] = unitOnASlot($bank, $staff);
            app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff, occurredAt: $stated->copy()->subHour()->toDateTimeString());
            app(IssueBloodUnitAction::class)->handle($unit->fresh(), $staff, occurredAt: $stated->toDateTimeString());

            return [$unit, BloodUnitAction::Issued];
        })(),
    };

    expect($unit->timeline()->where('action', $action)->first()->occured_at->equalTo($stated))->toBeTrue();
})->with(['screening', 'aliquot', 'discard', 'crossmatch', 'issue']);

it('refuses a time in the future or before the unit\'s previous event (R4.2)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);
    $unit->timeline()->create([
        'action' => BloodUnitAction::Collected,
        'recorded_by' => $staff->getKey(),
        'bsf_verified_id_at_time' => $bank->getKey(),
        'description' => 'Collected.',
        'occured_at' => now()->subHours(5),
    ]);

    foreach ([now()->addHour(), now()->subHours(6)] as $refused) {
        expect(fn () => app(DiscardBloodUnitAction::class)->handle($unit->fresh(), $staff, occurredAt: $refused->toDateTimeString()))
            ->toThrow(ValidationException::class);
    }
});
