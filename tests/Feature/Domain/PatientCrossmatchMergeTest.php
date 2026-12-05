<?php

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnitTimeline;
use App\Models\Patient;
use App\Services\PatientRoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.5, R5.6 — crossmatch results follow the patient. Merging two patients moves the duplicate's results to the one kept, and is
| refused outright when the two have opposite results for the same unit, since the merge would turn a pass into a failure or the
| other way for requests already linked or issued. A result is cleared of its patient when the patient is deleted.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Admin')), $this->bank, 'ADMINISTRATOR');
});

/** A patient of the facility with an open request for the unit's own type and a slot for its component. */
function mergePatient(object $test, string $line): Patient
{
    $request = T::request($test->bank, $test->staff, patientId: T::patient($test->bank, $test->staff, $line));
    T::requestUnit($request);

    return Patient::query()->findOrFail($request->patient_id);
}

function crossmatch(object $test, $unit, Patient $patient, string $result): void
{
    app(RecordCrossmatchResultAction::class)->handle($unit->fresh(), $patient->getKey(), $result, $test->staff);
}

it('refuses to merge two patients with opposite crossmatch results for the same unit, and changes nothing (R4.2.5, R5.6)', function (): void {
    $kept = mergePatient($this, 'Maria Santos');
    $duplicate = mergePatient($this, 'Maria S Santos');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    crossmatch($this, $unit, $kept, 'PASSED');
    crossmatch($this, $unit, $duplicate, 'FAILED');

    expect(fn () => app(PatientRoster::class)->merge($duplicate, $kept, $this->staff, confirmDifferences: true))
        ->toThrow(ValidationException::class, 'conflicting crossmatch');

    expect(Patient::query()->whereKey($duplicate->getKey())->exists())->toBeTrue()
        ->and(BloodUnitTimeline::query()->where('patient_id', $duplicate->getKey())->count())->toBe(1);
});

it('moves the duplicate\'s crossmatch results to the patient kept, when they do not conflict (R4.2.5, R5.6)', function (): void {
    $kept = mergePatient($this, 'Maria Santos');
    $duplicate = mergePatient($this, 'Maria S Santos');
    $one = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $two = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    // Different units, and the same unit with the same result for both: no conflict.
    crossmatch($this, $one, $duplicate, 'FAILED');
    crossmatch($this, $two, $kept, 'PASSED');
    crossmatch($this, $two, $duplicate, 'PASSED');

    app(PatientRoster::class)->merge($duplicate, $kept, $this->staff, confirmDifferences: true);

    expect(BloodUnitTimeline::query()->where('patient_id', $kept->getKey())->count())->toBe(3)
        ->and(Patient::query()->whereKey($duplicate->getKey())->exists())->toBeFalse();
});

it('clears the patient from a crossmatch result when the patient is deleted (R4.2.5, R2.7)', function (): void {
    $patient = mergePatient($this, 'Maria Santos');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    crossmatch($this, $unit, $patient, 'PASSED');

    // Retention takes the patient off the requests first, then removes them.
    DB::table('blood_requests')->where('patient_id', $patient->getKey())->update(['patient_id' => null]);
    $patient->delete();

    $row = BloodUnitTimeline::query()->where('blood_id', $unit->getKey())->where('action', 'PASSED_CROSSMATCHING')->firstOrFail();

    expect($row->patient_id)->toBeNull()
        ->and($row->request_id)->not->toBeNull();
});
