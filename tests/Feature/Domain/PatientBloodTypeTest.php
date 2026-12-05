<?php

use App\Actions\CreateBloodRequestAction;
use App\Actions\EditBloodRequestAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\CreateBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\EditBloodRequest;
use App\Models\BloodRequest;
use App\Models\DonationAttempt;
use App\Models\Patient;
use App\Services\PatientRoster;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.6 (B174, drafted) — a patient has one blood type, the type of their latest request. A request of another type is refused while one
| of the patient's requests is open (cancel it first); with none open the new request's type is the patient's from then on.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function typedRequest(object $test, string|int $patient, string $type = 'O', string $rh = 'POSITIVE'): BloodRequest
{
    return app(CreateBloodRequestAction::class)->handle([
        'physician' => ppl('Dr. Lorna Reyes', physician: true),
        'patient' => $patient,
        'blood_type' => $type,
        'rh_factor' => $rh,
        'is_emergency' => false,
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ], $test->staff);
}

it('gives the patient the blood type of the request made for them (R5.6)', function (): void {
    $patient = Patient::query()->findOrFail((int) ppat('Maria Dela Cruz'));

    expect($patient->bloodType())->toBeNull();

    typedRequest($this, $patient->getKey(), 'A', 'NEGATIVE');

    expect($patient->fresh()->bloodType())->toBe('A-');
});

it('refuses a request of another blood type while one of the patient\'s is open, naming it, and takes the same type (R5.6)', function (string $status): void {
    $patient = (int) ppat('Maria Dela Cruz');
    $open = typedRequest($this, $patient, 'O', 'POSITIVE');
    $open->update(['status' => $status]);

    expect(fn () => typedRequest($this, $patient, 'A', 'POSITIVE'))
        ->toThrow(ValidationException::class, 'open request for O+');

    try {
        typedRequest($this, $patient, 'A', 'POSITIVE');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['blood_type'])
            ->and($exception->errors()['blood_type'][0])->toContain('Cancel it');
    }

    // The same type is no conflict, and a patient's Rh is part of the type.
    expect(typedRequest($this, $patient, 'O', 'POSITIVE')->patient_id)->toBe($patient)
        ->and(fn () => typedRequest($this, $patient, 'O', 'NEGATIVE'))->toThrow(ValidationException::class);
})->with(['pending' => 'PENDING', 'units assigned' => 'UNITS_ASSIGNED', 'units on site' => 'UNITS_ON_SITE']);

it('takes a request of another blood type once the open one is cancelled or done, and the latest type is the patient\'s (R5.6)', function (string $status): void {
    $patient = Patient::query()->findOrFail((int) ppat('Maria Dela Cruz'));
    typedRequest($this, $patient->getKey(), 'O', 'POSITIVE')->update(['status' => $status]);

    typedRequest($this, $patient->getKey(), 'B', 'POSITIVE');

    expect($patient->fresh()->bloodType())->toBe('B+');
})->with(['cancelled' => 'CANCELLED', 'done' => 'DONE']);

it('leaves a paper request out of it, since its patient is only typed (R5.6, R5.2)', function (): void {
    $patient = Patient::query()->findOrFail((int) ppat('Maria Dela Cruz'));
    typedRequest($this, $patient->getKey(), 'O', 'POSITIVE');

    $paper = T::request($this->bank, $this->staff, 'AB', 'NEGATIVE', forUnverifiedFacility: T::unverifiedFacility());

    expect($paper->patient_id)->toBeNull()
        ->and($patient->fresh()->bloodType())->toBe('O+');
});

it('does not move an open request onto a patient who is open for another blood type, and moves it otherwise (R5.6)', function (): void {
    $maria = Patient::query()->findOrFail((int) ppat('Maria Dela Cruz'));
    $juan = Patient::query()->findOrFail((int) ppat('Juan Cruz'));
    $request = typedRequest($this, $maria->getKey(), 'O', 'POSITIVE');
    typedRequest($this, $juan->getKey(), 'A', 'POSITIVE');

    expect(fn () => app(EditBloodRequestAction::class)->handle($request, $this->staff, ['patient' => $juan->getKey()]))
        ->toThrow(ValidationException::class, 'open request for A+');

    $ana = Patient::query()->findOrFail((int) ppat('Ana Reyes'));
    app(EditBloodRequestAction::class)->handle($request, $this->staff, ['patient' => $ana->getKey()]);

    expect($ana->fresh()->bloodType())->toBe('O+');
});

it('refuses to merge two patients that are each open for a different blood type, and keeps the latest type otherwise (R5.6)', function (): void {
    $kept = Patient::query()->findOrFail((int) ppat('Maria Santos', birthdate: '1990-01-01'));
    $duplicate = Patient::query()->findOrFail((int) ppat('Maria S Santos', birthdate: '1990-01-01'));
    typedRequest($this, $kept->getKey(), 'O', 'POSITIVE');
    $other = typedRequest($this, $duplicate->getKey(), 'B', 'NEGATIVE');

    expect(fn () => app(PatientRoster::class)->merge($duplicate, $kept, $this->staff, confirmDifferences: true))
        ->toThrow(ValidationException::class, 'different blood types');

    $other->update(['status' => 'CANCELLED', 'requested_at' => now()->addMinute()]);

    app(PatientRoster::class)->merge($duplicate, $kept, $this->staff, confirmDifferences: true);

    expect($kept->fresh()->bloodType())->toBe('B-');
});

it('sends the patients a search found to the form with their blood types, and shows a refusal on the blood type field (R5.6)', function (): void {
    $maria = Patient::query()->findOrFail((int) ppat('Maria Dela Cruz'));
    $juan = Patient::query()->findOrFail((int) ppat('Juan Cruz'));
    typedRequest($this, $maria->getKey(), 'AB', 'NEGATIVE');

    $page = Livewire::test(CreateBloodRequest::class);
    $page->call('rememberPatientBloodTypes', [$maria->getKey(), $juan->getKey()]);

    // A patient with no type yet is left out.
    $page->assertSet('patientBloodTypes', ['p'.$maria->getKey() => 'AB|NEGATIVE']);

    $page->fillForm([
        'physician' => ppl('Dr. Lorna Reyes', physician: true),
        'patient' => (string) $maria->getKey(),
        'blood_type' => 'O|POSITIVE',
        'component_1' => 'WHOLE_BLOOD',
        'quantity_1' => 1,
    ])->call('submit')->assertHasErrors(['data.blood_type']);
});

/*
| R5.1 (B175, drafted) — editing a request's blood type: only while nothing was done about the request, never a paper request's, and a
| patient with other requests open of the old type keeps them consistent by refusing.
*/

it('changes the blood type of a request nothing was done about, and the patient\'s type follows (R5.1, R5.6, B175)', function (): void {
    $patient = Patient::query()->findOrFail((int) ppat('Maria Dela Cruz'));
    $request = typedRequest($this, $patient->getKey(), 'O', 'POSITIVE');

    $edited = app(EditBloodRequestAction::class)->handle($request, $this->staff, ['blood_type' => 'AB', 'rh_factor' => 'NEGATIVE'], $request->version);

    expect($edited->blood_type)->toBe('AB')
        ->and($edited->rh_factor)->toBe('NEGATIVE')
        ->and($edited->version)->toBe($request->version + 1)
        ->and($patient->fresh()->bloodType())->toBe('AB-')
        ->and($edited->timeline()->where('action', 'BLOOD_TYPE_CHANGED')->count())->toBe(1);
});

it('refuses to change the blood type once a unit is linked, the request is published, a donation is under way or it is closed (R5.1, B175)', function (Closure $happen): void {
    $request = typedRequest($this, (int) ppat('Maria Dela Cruz'), 'O', 'POSITIVE');
    $happen($request);

    expect(fn () => app(EditBloodRequestAction::class)->handle($request, $this->staff, ['blood_type' => 'A', 'rh_factor' => 'POSITIVE']))
        ->toThrow(ValidationException::class);

    expect($request->fresh()->blood_type)->toBe('O');
})->with([
    'a unit is linked' => [fn (BloodRequest $request) => $request->units()->first()->update(['status' => 'SCREENING_UNIT'])],
    'published' => [fn (BloodRequest $request) => $request->update(['published_at' => now()])],
    'a donation is under way' => [fn (BloodRequest $request) => DonationAttempt::factory()->create(['request_id' => $request->getKey(), 'status' => DonationAttemptStatus::WaitingInterview->value, 'ended_at' => null])],
    'closed' => [fn (BloodRequest $request) => $request->update(['status' => 'CANCELLED'])],
]);

it('refuses to change the blood type while the patient has another request open of the old one, naming it (R5.6, B175)', function (): void {
    $patient = (int) ppat('Maria Dela Cruz');
    typedRequest($this, $patient, 'O', 'POSITIVE');
    $second = typedRequest($this, $patient, 'O', 'POSITIVE');

    expect(fn () => app(EditBloodRequestAction::class)->handle($second, $this->staff, ['blood_type' => 'B', 'rh_factor' => 'POSITIVE']))
        ->toThrow(ValidationException::class, 'open request for O+');
});

it('refuses a paper request\'s blood type, which belongs to its donation, and sends the same type back without a change (R5.2, B175)', function (): void {
    $paper = T::request($this->bank, $this->staff, 'AB', 'NEGATIVE', forUnverifiedFacility: T::unverifiedFacility());

    expect(fn () => app(EditBloodRequestAction::class)->handle($paper, $this->staff, ['blood_type' => 'A', 'rh_factor' => 'POSITIVE']))
        ->toThrow(ValidationException::class)
        ->and(app(EditBloodRequestAction::class)->handle($paper, $this->staff, ['blood_type' => 'AB', 'rh_factor' => 'NEGATIVE'])->version)->toBe($paper->version);
});

it('saves only what the form changed, in one version, and writes nothing when nothing changed (R5.1)', function (): void {
    $patient = (int) ppat('Maria Dela Cruz');
    $request = typedRequest($this, $patient, 'O', 'POSITIVE');
    $same = ['patient' => $patient, 'physician' => 'p:'.$request->physician_personnel_id, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'is_emergency' => false];

    expect(app(EditBloodRequestAction::class)->handle($request, $this->staff, $same)->version)->toBe($request->version)
        ->and($request->timeline()->where('action', '!=', 'REQUEST_MADE')->count())->toBe(0);

    $edited = app(EditBloodRequestAction::class)->handle($request, $this->staff, [...$same, 'is_emergency' => true]);

    expect($edited->version)->toBe($request->version + 1)
        ->and($edited->timeline()->where('action', '!=', 'REQUEST_MADE')->pluck('action')->map->value->all())->toBe(['EMERGENCY_MARKED']);
});

it('edits the blood type on the form, disables the field with the reason once a unit is linked, and shows a refusal on the field (R5.1, B175)', function (): void {
    $patient = (int) ppat('Maria Dela Cruz');
    $request = typedRequest($this, $patient, 'O', 'POSITIVE');
    $page = fn () => Livewire::withQueryParams(['request' => $request->getKey()])->test(EditBloodRequest::class);

    $page()->assertFormFieldIsEnabled('blood_type')
        ->fillForm(['blood_type' => 'B|NEGATIVE'])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect($request->fresh()->blood_type)->toBe('B');

    // Another open request of the patient's old type: the form refuses on the field itself.
    $other = typedRequest($this, $patient, 'B', 'NEGATIVE');
    $page()->fillForm(['blood_type' => 'A|POSITIVE'])
        ->call('submit')
        ->assertHasFormErrors(['blood_type']);

    $request->units()->first()->update(['status' => 'SCREENING_UNIT']);
    $other->update(['status' => 'CANCELLED']);

    $page()->assertFormFieldIsDisabled('blood_type');
});
