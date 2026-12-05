<?php

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodUnitStatus;
use App\Models\Patient;
use App\Services\BloodUnits\CrossmatchPatientFinder;
use Filament\Facades\Filament;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.5 — the patients a unit can be crossmatched with: this facility's own patients with an open request the unit
| fits (its blood type and a slot for its component), one result per pair. R7.4: never another facility's patient.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'STAFF');
    $this->unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $this->finder = app(CrossmatchPatientFinder::class);

    // A card links to its unit's page, which is a page of the facility's panel.
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

/** A patient of the facility with an open request for the unit's own type and a slot for its component. */
function fittingPatient(object $test, string $line = 'Maria Bautista'): Patient
{
    $request = T::request($test->bank, $test->staff, patientId: T::patient($test->bank, $test->staff, $line));
    T::requestUnit($request);

    return Patient::query()->findOrFail($request->patient_id);
}

it('offers a patient with an open request the unit fits, found by a word of the name, and says nothing against them (R4.2.5)', function (): void {
    $patient = fittingPatient($this);

    expect($this->finder->search($this->staff, $this->unit, 'bautis'))->toBe([(string) $patient->getKey() => $patient->label()])
        ->and($this->finder->find($this->staff, $this->unit, $patient->getKey())?->getKey())->toBe($patient->getKey())
        // Nothing is offered for a blank search, so the whole list is never read out.
        ->and($this->finder->search($this->staff, $this->unit, '  '))->toBe([]);
});

it('lists a patient the unit cannot be crossmatched with, followed by why (R4.2.5)', function (string $case, string $reason): void {
    $patient = Patient::query()->findOrFail(T::patient($this->bank, $this->staff, 'Juan Cruz'));
    $request = T::request($this->bank, $this->staff, patientId: $patient->getKey());

    match ($case) {
        'no request' => $request->delete(),
        'closed request' => (function () use ($request): void {
            T::requestUnit($request);
            $request->update(['status' => 'DONE']);
        })(),
        'another blood type' => (function () use ($request): void {
            T::requestUnit($request);
            $request->update(['blood_type' => 'A']);
        })(),
        'no slot for the component' => T::requestUnit($request, 'PLATELETS'),
        'blocked' => (function () use ($request, $patient): void {
            T::requestUnit($request);
            $patient->update(['blocked_at' => now()]);
        })(),
    };

    $listed = $this->finder->search($this->staff, $this->unit, 'cruz');

    expect($listed[(string) $patient->getKey()])->toContain($reason)
        ->and($this->finder->find($this->staff, $this->unit, $patient->getKey()))->toBeNull();
})->with([
    'no request' => ['no request', 'No open blood request'],
    'closed request' => ['closed request', 'No open blood request'],
    'another blood type' => ['another blood type', 'blood type'],
    'no slot for the component' => ['no slot for the component', 'slot for this unit'],
    'blocked' => ['blocked', 'blocked'],
]);

it('lists a patient the unit was already crossmatched with, but cannot be chosen (R4.2.5)', function (string $result): void {
    $patient = fittingPatient($this);

    app(RecordCrossmatchResultAction::class)->handle($this->unit, $patient->getKey(), $result, $this->staff);

    expect($this->finder->search($this->staff, $this->unit, 'maria')[(string) $patient->getKey()])->toContain('Already crossmatched')
        ->and($this->finder->find($this->staff, $this->unit->fresh(), $patient->getKey()))->toBeNull();
})->with(['compatible' => 'PASSED', 'incompatible' => 'FAILED']);

it('never offers another facility\'s patient, or one that is only typed on a paper request (R4.2.5, R7.4)', function (): void {
    $peer = T::facility('Maasin Blood Bank');
    $peerStaff = T::staff(T::user(T::profile()), $peer);
    $theirs = T::request($peer, $peerStaff, published: true);
    T::requestUnit($theirs);

    $paper = T::request($this->bank, $this->staff, forUnverifiedFacility: T::unverifiedFacility());
    T::requestUnit($paper);

    expect($this->finder->search($this->staff, $this->unit, 'requested'))->toBe([])
        ->and($this->finder->find($this->staff, $this->unit, $theirs->patient_id))->toBeNull();
});

it('starts on the patient of the request the unit is reserved for, when it is the facility\'s own and can be chosen (R4.2.5)', function (): void {
    $patient = fittingPatient($this, 'Ana Reyes');
    $request = $patient->requests()->firstOrFail();
    $slot = $request->units()->firstOrFail();

    expect($this->finder->reservedFor($this->staff, $this->unit))->toBeNull();

    $this->unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    expect($this->finder->reservedFor($this->staff, $this->unit->fresh())?->getKey())->toBe($patient->getKey());

    // Reserved for another facility's request: no patient of this facility to start on.
    $peer = T::facility('Maasin Blood Bank');
    $theirs = T::request($peer, T::staff(T::user(T::profile()), $peer), published: true);
    $this->unit->update(['request_id' => $theirs->getKey(), 'request_unit_id' => T::requestUnit($theirs)->getKey()]);

    expect($this->finder->reservedFor($this->staff, $this->unit->fresh()))->toBeNull();
});

it('records against the request the unit is linked to, and otherwise the emergency, then the oldest (R4.2.5)', function (): void {
    $patient = Patient::query()->findOrFail(T::patient($this->bank, $this->staff, 'Ben Santos'));
    $older = T::request($this->bank, $this->staff, patientId: $patient->getKey());
    T::requestUnit($older);
    $older->update(['requested_at' => now()->subDays(3)]);
    $emergency = T::request($this->bank, $this->staff, patientId: $patient->getKey());
    T::requestUnit($emergency);
    $emergency->update(['is_emergency' => true]);
    $linked = T::request($this->bank, $this->staff, patientId: $patient->getKey());
    $slot = T::requestUnit($linked);

    expect($this->finder->requestFor($patient, $this->unit)?->getKey())->toBe($emergency->getKey());

    $this->unit->update(['request_id' => $linked->getKey(), 'request_unit_id' => $slot->getKey()]);

    expect($this->finder->requestFor($patient, $this->unit->fresh())?->getKey())->toBe($linked->getKey());
});

it('offers a patient the stored units that fit one of their open requests, the one linked to a request of theirs first (R4.2.5)', function (): void {
    $patient = fittingPatient($this, 'Ana Reyes');
    $request = $patient->requests()->firstOrFail();
    $slot = $request->units()->firstOrFail();

    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->addDays(2)]);
    $linked = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->addDays(20)]);
    $linked->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    // Not offered: another blood type, still in screening, past its expiration, another facility's.
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['type' => 'A']);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]);
    $peer = T::facility('Maasin Blood Bank');
    T::unit($peer, T::staff(T::user(T::profile()), $peer), BloodUnitStatus::Stored);

    $page = $this->finder->unitCards($this->staff, $patient);

    expect($page['total'])->toBe(3)
        ->and($page['cards'][0]['serial'])->toBe($linked->getKey())
        ->and($page['cards'][0]['blocked'])->toBeNull()
        // The units already added are left out.
        ->and($this->finder->unitCards($this->staff, $patient, added: [$linked->getKey()])['total'])->toBe(2)
        ->and($this->finder->linkedUnit($this->staff, $patient)?->getKey())->toBe($linked->getKey());
});

it('finds a stored unit by the start of its serial number, carrying why it cannot be crossmatched with the patient, never another facility\'s (R4.2.5, R7.4)', function (): void {
    $patient = fittingPatient($this, 'Ana Reyes');
    $fits = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $other = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['type' => 'A']);
    $peer = T::facility('Maasin Blood Bank');
    $theirs = T::unit($peer, T::staff(T::user(T::profile()), $peer), BloodUnitStatus::Stored);

    $found = $this->finder->unitCards($this->staff, $patient, substr($other->getKey(), 0, 12))['cards'];

    expect($found)->toHaveCount(1)
        ->and($found[0]['blocked'])->toContain('blood type')
        ->and($this->finder->findUnit($this->staff, $patient, $other->getKey()))->toBeNull()
        ->and($this->finder->findUnit($this->staff, $patient, $fits->getKey())?->getKey())->toBe($fits->getKey())
        ->and($this->finder->unitCards($this->staff, $patient, substr($theirs->getKey(), 0, 12))['cards'])->toBe([])
        ->and($this->finder->findUnit($this->staff, $patient, $theirs->getKey()))->toBeNull();
});

it('says why a unit is not one the facility holds in storage (R4.2.5)', function (): void {
    $stored = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $waiting = T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined);
    $peer = T::facility('Maasin Blood Bank');
    $theirs = T::unit($peer, T::staff(T::user(T::profile()), $peer), BloodUnitStatus::Stored);

    expect($this->finder->notStoredReason($this->staff, $stored))->toBeNull()
        ->and($this->finder->notStoredReason($this->staff, $waiting))->toContain('stored unit')
        ->and($this->finder->notStoredReason($this->staff, $theirs))->toContain('held by this facility');
});

it('says nothing can be crossmatched for a patient who is blocked or has no open request (R4.2.5)', function (): void {
    $patient = Patient::query()->findOrFail(T::patient($this->bank, $this->staff, 'Juan Cruz'));

    expect($this->finder->patientBlocker($patient))->toBe('No open blood request.');

    $request = T::request($this->bank, $this->staff, patientId: $patient->getKey());
    T::requestUnit($request);

    expect($this->finder->patientBlocker($patient))->toBeNull();

    $patient->update(['blocked_at' => now()]);

    expect($this->finder->patientBlocker($patient->fresh()))->toBe('This patient is blocked.');
});
