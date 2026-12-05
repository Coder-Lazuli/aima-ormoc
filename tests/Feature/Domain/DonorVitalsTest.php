<?php

use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\Profile;
use App\Support\DonorVitals;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.1 (drafted) - a donor's measurements at the physical examination must be within limits for
| the examination to be recorded as passed: blood pressure 90–170 over 60–120, pulse 60–100,
| temperature 34–37.5 °C, weight 50–500 kg. The initial screening's hemoglobin must be within the
| range for the donor's sex (males 13.5–18.5, females 12.5–17.6 g/dL). Outside them staff defer the donor.
| Clinical overriding is a known limitation (decisions.md).
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 15, 14, 0, 0));

    $this->bank = T::facility('Vitals Bank');
    $this->staff = T::staff(T::user(T::profile('Vitals', 'Staff')), $this->bank);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** An attempt waiting for its physical examination. */
function examinationAttempt(): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor'.uniqid())),
        bloodBank: test()->bank,
        actor: test()->staff,
    );

    return app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], test()->staff, baseVersion: $attempt->version,
    );
}

function examine(DonationAttempt $attempt, array $over = []): DonationAttempt
{
    return app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedPhysicalExamination,
        [
            'examined_by' => ppl('Dr E'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => 36.5,
            'pulse_rate_bpm' => 72, 'weight_kg' => 60,
            ...$over,
        ],
        test()->staff,
        baseVersion: $attempt->version,
    );
}

it('accepts measurements exactly at each limit (R4.1)', function (array $over): void {
    $after = examine(examinationAttempt(), $over);

    expect($after->status)->toBe(DonationAttemptStatus::WaitingCheckup);
})->with([
    'lowest' => [['blood_pressure_mmhg' => '90/60', 'temperature_c' => 34, 'pulse_rate_bpm' => 60, 'weight_kg' => 50]],
    'highest' => [['blood_pressure_mmhg' => '170/120', 'temperature_c' => 37.5, 'pulse_rate_bpm' => 100, 'weight_kg' => 500]],
]);

it('refuses a measurement outside its limit and records nothing (R4.1)', function (array $over, string $message): void {
    $attempt = examinationAttempt();

    expect(fn () => examine($attempt, $over))->toThrow(ValidationException::class, $message);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($attempt->fresh()->temperature_c)->toBeNull();
})->with([
    'temperature above' => [['temperature_c' => 37.6], 'temperature must be between 34 and 37.5'],
    'temperature below' => [['temperature_c' => 33.9], 'temperature must be between 34 and 37.5'],
    'pulse above' => [['pulse_rate_bpm' => 101], 'pulse must be between 60 and 100'],
    'pulse below' => [['pulse_rate_bpm' => 59], 'pulse must be between 60 and 100'],
    'weight below' => [['weight_kg' => 49.9], 'weight must be between 50 and 500'],
    'weight above' => [['weight_kg' => 501], 'weight must be between 50 and 500'],
    'systolic above' => [['blood_pressure_mmhg' => '171/80'], 'blood pressure must be 90 to 170 systolic'],
    'systolic below' => [['blood_pressure_mmhg' => '89/70'], 'blood pressure must be 90 to 170 systolic'],
    'diastolic above' => [['blood_pressure_mmhg' => '140/121'], 'blood pressure must be 90 to 170 systolic'],
    'diastolic below' => [['blood_pressure_mmhg' => '110/59'], 'blood pressure must be 90 to 170 systolic'],
    'diastolic not under systolic' => [['blood_pressure_mmhg' => '90/100'], 'blood pressure must be 90 to 170 systolic'],
    'not written as two numbers' => [['blood_pressure_mmhg' => '120'], 'systolic/diastolic'],
]);

it('takes the blood pressure as two numbers and keeps it as systolic/diastolic (R4.1)', function (): void {
    $attempt = examinationAttempt();

    $after = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedPhysicalExamination,
        [
            'examined_by' => ppl('Dr E'), 'blood_pressure_systolic' => '118', 'blood_pressure_diastolic' => '76',
            'temperature_c' => 36.5, 'pulse_rate_bpm' => 72, 'weight_kg' => 60,
        ],
        $this->staff,
        baseVersion: $attempt->version,
    );

    expect($after->blood_pressure_mmhg)->toBe('118/76');
});

it('refuses two blood pressure numbers that are out of range or incomplete (R4.1)', function (): void {
    $attempt = examinationAttempt();
    $base = ['examined_by' => ppl('Dr E'), 'temperature_c' => 36.5, 'pulse_rate_bpm' => 72, 'weight_kg' => 60];
    $record = fn (array $bp) => app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::PassedPhysicalExamination, [...$base, ...$bp], $this->staff, baseVersion: $attempt->version,
    );

    expect(fn () => $record(['blood_pressure_systolic' => '171', 'blood_pressure_diastolic' => '80']))->toThrow(ValidationException::class)
        ->and(fn () => $record(['blood_pressure_systolic' => '120']))->toThrow(ValidationException::class);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination);
});

it('lets staff defer a donor whose measurements are outside the limits (R4.1)', function (): void {
    $attempt = examinationAttempt();

    $deferred = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'amount' => 1, 'unit' => 'weeks', 'outcome_notes' => 'Temperature 38.1 °C', 'examined_by' => ppl('Dr E')],
        $this->staff,
        baseVersion: $attempt->version,
    );

    expect($deferred->status)->toBe(DonationAttemptStatus::Deferred);
});

/** An attempt waiting for its initial screening, for a donor of the given sex with or without a blood type on record. */
function screeningAttempt(bool $donorHasType, string $sex = 'MALE'): DonationAttempt
{
    $attempt = examine(examinationAttempt());
    Profile::query()->whereKey($attempt->donor->profile_id)->update(['sex' => $sex]);
    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr C')], test()->staff, baseVersion: $attempt->version,
    );

    if (! $donorHasType) {
        $attempt->donor->update(['blood_type' => null, 'rh_factor' => null]);
    }

    return $attempt->fresh();
}

function screen(DonationAttempt $attempt, array $over = []): DonationAttempt
{
    return app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInitialScreening,
        ['screened_by' => ppl('Dr S'), 'blood_group' => 'A+', 'hemoglobin' => '14.5', ...$over],
        test()->staff,
        baseVersion: $attempt->version,
    );
}

it('accepts hemoglobin exactly at each limit of the donor\'s sex (R4.1)', function (string $sex, string $hemoglobin): void {
    expect(screen(screeningAttempt(false, $sex), ['hemoglobin' => $hemoglobin])->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy);
})->with([
    'male lowest' => ['MALE', '13.5'],
    'male highest' => ['MALE', '18.5'],
    'female lowest' => ['FEMALE', '12.5'],
    'female highest' => ['FEMALE', '17.6'],
]);

it('refuses hemoglobin outside the range of the donor\'s sex and records nothing (R4.1)', function (string $sex, string $hemoglobin, string $message): void {
    $attempt = screeningAttempt(false, $sex);

    expect(fn () => screen($attempt, ['hemoglobin' => $hemoglobin]))->toThrow(ValidationException::class, $message);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingInitialScreening)
        ->and($attempt->fresh()->hemoglobin)->toBeNull()
        ->and($attempt->donor->fresh()->blood_type)->toBeNull();
})->with([
    'male below' => ['MALE', '13.4', 'hemoglobin must be between 13.5 and 18.5 g/dL for a male donor'],
    'male above' => ['MALE', '18.6', 'hemoglobin must be between 13.5 and 18.5 g/dL for a male donor'],
    'female below' => ['FEMALE', '12.4', 'hemoglobin must be between 12.5 and 17.6 g/dL for a female donor'],
    'female above' => ['FEMALE', '17.7', 'hemoglobin must be between 12.5 and 17.6 g/dL for a female donor'],
    'not a number' => ['MALE', '14.5 g/dL', 'hemoglobin must be between'],
]);

it('takes the blood type as one of the eight and keeps it as type and Rh factor (R4.1)', function (string $group, string $type, string $rh): void {
    $after = screen(screeningAttempt(false), ['blood_group' => $group]);

    expect($after->blood_type)->toBe($type)->and($after->rh_factor)->toBe($rh);
})->with([
    ['A+', 'A', 'POSITIVE'], ['A-', 'A', 'NEGATIVE'], ['B+', 'B', 'POSITIVE'], ['B-', 'B', 'NEGATIVE'],
    ['AB+', 'AB', 'POSITIVE'], ['AB-', 'AB', 'NEGATIVE'], ['O+', 'O', 'POSITIVE'], ['O-', 'O', 'NEGATIVE'],
]);

it('refuses a blood type that is not one of the eight (R4.1)', function (): void {
    $attempt = screeningAttempt(false);

    expect(fn () => screen($attempt, ['blood_group' => 'C+']))->toThrow(ValidationException::class)
        ->and(fn () => screen($attempt, ['blood_group' => '']))->toThrow(ValidationException::class);
});

it('gives a donor with no blood type on record the one the screening found (R4.1)', function (): void {
    $attempt = screeningAttempt(false);
    $before = $attempt->donor->fresh()->version;

    screen($attempt, ['blood_group' => 'O-']);

    $donor = $attempt->donor->fresh();

    expect($donor->blood_type)->toBe('O')->and($donor->rh_factor)->toBe('NEGATIVE')
        ->and($donor->version)->toBe($before + 1);
});

it('uses the blood type on record when none is chosen, and never changes it (R4.1)', function (): void {
    $attempt = screeningAttempt(true);
    $attempt->donor->update(['blood_type' => 'B', 'rh_factor' => 'POSITIVE']);
    $attempt = $attempt->fresh();

    $after = screen($attempt, ['blood_group' => '']);

    expect($after->blood_type)->toBe('B')->and($after->rh_factor)->toBe('POSITIVE')
        ->and($after->donor->fresh()->blood_type)->toBe('B');
});

it('starts every measurement on a value that passes its own limit, so an unchanged form records a pass (R4.1)', function (string $sex): void {
    $starting = DonorVitals::startingValues(array_keys(DonorVitals::STARTING_VALUES), $sex);

    $validator = Validator::make([
        ...$starting,
        'blood_pressure_mmhg' => $starting['blood_pressure_systolic'].'/'.$starting['blood_pressure_diastolic'],
    ], [...DonorVitals::rules(), ...DonorVitals::screeningRules($sex)]);

    expect($validator->errors()->all())->toBe([])
        ->and(DonorVitals::bloodPressureError($starting['blood_pressure_systolic'].'/'.$starting['blood_pressure_diastolic']))->toBeNull();
})->with(['MALE', 'FEMALE']);
