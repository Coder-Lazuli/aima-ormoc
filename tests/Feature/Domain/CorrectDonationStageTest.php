<?php

use App\Actions\CorrectDonationStageAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\FacilityPersonnel;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.1 (drafted) — a stage recorded as passed is corrected while the attempt is open: its values are replaced by passing
| ones, or it is found to have failed and the donor is deferred. Both are appended, and neither erases what was recorded.
*/

beforeEach(function (): void {
    Filament::setTenant(null);

    $this->profile = T::profile();
    $this->donor = T::donor($this->profile);
    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Ana')), $this->bank);
});

function examData(array $override = []): array
{
    return [
        'examined_by' => ppl('Dr Examiner'),
        'blood_pressure_mmhg' => '120/80',
        'temperature_c' => '36.5',
        'pulse_rate_bpm' => 72,
        'weight_kg' => '60.50',
        ...$override,
    ];
}

/** An attempt that has passed the first $stages stages (1 interview, 2 examination, 3 checkup, 4 initial screening). */
function attemptPassing(int $stages): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(test()->donor, test()->bank, test()->staff);

    $steps = [
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, examData()],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        [DonationAction::PassedInitialScreening, ['screened_by' => ppl('Nurse Screen'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'hemoglobin' => '14.5']],
    ];

    foreach (array_slice($steps, 0, $stages) as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, test()->staff, baseVersion: $attempt->version);
    }

    return $attempt;
}

function correct(DonationAttempt $attempt, DonationAction $stage, array $data, ?BsfStaffAccount $by = null): DonationAttempt
{
    return app(CorrectDonationStageAction::class)->handle($attempt, $stage, $data, $by ?? test()->staff, baseVersion: $attempt->version);
}

it('replaces a stage\'s values with others that pass, keeps what they were, and moves nothing else (R4.1)', function (): void {
    $attempt = attemptPassing(2);
    $before = $attempt->timeline()->count();
    $status = $attempt->status;

    $corrected = correct($attempt, DonationAction::PassedPhysicalExamination, examData([
        'weight_kg' => '65.00',
        'blood_pressure_mmhg' => '118/76',
        'reason' => 'Typed the wrong weight.',
    ]));

    $entry = $corrected->timeline()->where('action', DonationAction::StageCorrected)->sole();

    expect($corrected->blood_pressure_mmhg)->toBe('118/76')
        ->and((float) $corrected->weight_kg)->toBe(65.0)
        ->and($corrected->status)->toBe($status)
        ->and($corrected->version)->toBe($attempt->version + 1)
        ->and($corrected->timeline()->count())->toBe($before + 1)
        ->and($entry->details['stage'])->toBe('examination')
        ->and($entry->details['reason'])->toBe('Typed the wrong weight.')
        ->and($entry->details['changes']['weight_kg'])->toBe(['from' => '60.50', 'to' => '65.00'])
        ->and($entry->details['changes']['blood_pressure_mmhg'])->toBe(['from' => '120/80', 'to' => '118/76'])
        ->and($entry->details['changes'])->not->toHaveKey('temperature_c')
        ->and($entry->recorded_by)->toBe($this->staff->getKey());

    // The result's own entry stays as it was, and the donor is untouched.
    expect($corrected->timeline()->where('action', DonationAction::PassedPhysicalExamination)->count())->toBe(1)
        ->and(Donor::query()->findOrFail($this->donor->getKey())->deferral_status)->toBe($this->donor->deferral_status);
});

it('corrects who did a stage through the facility\'s personnel list (R3.8, R4.1)', function (): void {
    $attempt = attemptPassing(1);

    $corrected = correct($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Correct Name'), 'reason' => 'Wrong interviewer.']);

    $person = FacilityPersonnel::query()->where('bsf_verified_id', $this->bank->getKey())->where('name', 'DR CORRECT NAME')->sole();

    expect($corrected->interviewed_by)->toBe('DR CORRECT NAME')
        ->and($corrected->interviewed_by_personnel_id)->toBe($person->getKey())
        // R3.8: the log says the person changed and never who, so a rename, a merge or the anonymizer has nothing to reach there.
        ->and($corrected->timeline()->where('action', DonationAction::StageCorrected)->sole()->details['changes']['interviewed_by'])
        ->toBe(['changed' => true]);

    expect(json_encode($corrected->timeline()->get()->pluck('details')->all()))
        ->not->toContain('DR INTERVIEWER')
        ->not->toContain('DR CORRECT NAME');
});

it('corrects the initial screening\'s hemoglobin and leaves its blood type alone (R4.1)', function (): void {
    $attempt = attemptPassing(4);

    $corrected = correct($attempt, DonationAction::PassedInitialScreening, [
        'screened_by' => ppl('Nurse Screen'),
        'hemoglobin' => '15.2',
        'blood_type' => 'AB',
        'rh_factor' => 'NEGATIVE',
        'reason' => 'Misread the analyser.',
    ]);

    expect((float) $corrected->hemoglobin)->toBe(15.2)
        ->and($corrected->blood_type)->toBe('O')
        ->and($corrected->rh_factor)->toBe('POSITIVE');
});

it('refuses a value the stage itself would refuse, and changes nothing (R4.1)', function (): void {
    $attempt = attemptPassing(2);

    expect(fn () => correct($attempt, DonationAction::PassedPhysicalExamination, examData(['weight_kg' => '20', 'reason' => 'Typo.'])))
        ->toThrow(ValidationException::class);

    expect($attempt->fresh()->version)->toBe($attempt->version)
        ->and((float) $attempt->fresh()->weight_kg)->toBe(60.5)
        ->and($attempt->timeline()->where('action', DonationAction::StageCorrected)->exists())->toBeFalse();
});

it('requires a reason, and refuses a correction that changes nothing (R4.1)', function (): void {
    $attempt = attemptPassing(2);

    expect(fn () => correct($attempt, DonationAction::PassedPhysicalExamination, examData(['weight_kg' => '65'])))
        ->toThrow(ValidationException::class, 'required');

    expect(fn () => correct($attempt, DonationAction::PassedPhysicalExamination, examData(['reason' => 'Looked again.'])))
        ->toThrow(ValidationException::class, 'Nothing was changed');

    expect($attempt->timeline()->where('action', DonationAction::StageCorrected)->count())->toBe(0);
});

it('corrects only a stage that has been passed, while the attempt is open (R4.1)', function (): void {
    $attempt = attemptPassing(1);

    // The examination is the stage the attempt is waiting on, not one it has passed.
    expect(fn () => correct($attempt, DonationAction::PassedPhysicalExamination, examData(['reason' => 'Early.'])))
        ->toThrow(ValidationException::class, 'not been passed yet');

    expect(CorrectDonationStageAction::canCorrect($attempt, DonationAction::PassedInterview))->toBeTrue()
        ->and(CorrectDonationStageAction::canCorrect($attempt, DonationAction::PassedPhysicalExamination))->toBeFalse();

    // Once it has ended, nothing is corrected.
    $ended = app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'Left.'], $this->staff, baseVersion: $attempt->version);

    expect(fn () => correct($ended, DonationAction::PassedInterview, ['interviewed_by' => ppl('Someone Else'), 'reason' => 'Late.']))
        ->toThrow(ValidationException::class, 'can no longer be changed')
        ->and(CorrectDonationStageAction::canCorrect($ended, DonationAction::PassedInterview))->toBeFalse();
});

it('refuses a page that has gone stale, and staff of another blood bank (R4.1)', function (): void {
    $attempt = attemptPassing(2);
    $stale = $attempt->version;

    correct($attempt, DonationAction::PassedPhysicalExamination, examData(['weight_kg' => '61', 'reason' => 'First.']));

    expect(fn () => app(CorrectDonationStageAction::class)->handle($attempt, DonationAction::PassedPhysicalExamination, examData(['weight_kg' => '62', 'reason' => 'Second.']), $this->staff, baseVersion: $stale))
        ->toThrow(ValidationException::class, 'modified by another user');

    $other = T::staff(T::user(T::profile('Other', 'Clerk')), T::facility('Other Blood Bank'));

    expect(fn () => correct($attempt->fresh(), DonationAction::PassedPhysicalExamination, examData(['weight_kg' => '63', 'reason' => 'Not ours.']), $other))
        ->toThrow(AuthorizationException::class);
});

it('does not hold the next step\'s time to a correction made after it (R4.1)', function (): void {
    $this->travelTo(now()->startOfMinute());
    $attempt = attemptPassing(2);

    $this->travel(30)->minutes();
    $corrected = correct($attempt, DonationAction::PassedPhysicalExamination, examData(['weight_kg' => '61', 'reason' => 'Typo.']));

    // The checkup happened ten minutes after the examination, before the correction was made: a note in the log is not a step.
    $next = app(RecordDonationStageAction::class)->handle(
        $corrected,
        DonationAction::PassedCheckup,
        ['checked_up_by' => ppl('Dr Checkup')],
        $this->staff,
        baseVersion: $corrected->version,
        occurredAt: now()->subMinutes(20),
    );

    expect($next->status)->toBe(DonationAttemptStatus::WaitingInitialScreening);
});

it('records a stage that did not pass as a deferral that names it, and keeps what was recorded (R4.1, R4.2.4)', function (): void {
    $attempt = attemptPassing(2);

    $deferred = app(CorrectDonationStageAction::class)->defer(
        $attempt,
        DonationAction::PassedPhysicalExamination,
        DeferralSeverity::Temporary,
        'The blood pressure was actually too high.',
        $this->staff,
        baseVersion: $attempt->version,
        amount: 2,
        unit: 'weeks',
    );

    $entry = $deferred->timeline()->where('action', DonationAction::Deferred)->sole();
    $last = $deferred->timeline()->orderByDesc('occured_at')->orderByDesc('id')->first();

    expect($deferred->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($deferred->outcome_notes)->toBe('The blood pressure was actually too high.')
        ->and($entry->details['corrects'])->toBe('examination')
        ->and($entry->details['stage'])->toBe('checkup')
        ->and($last->getKey())->toBe($entry->getKey())
        // What was recorded stays as it was, and nobody is named for a step that was not done.
        ->and($deferred->blood_pressure_mmhg)->toBe('120/80')
        ->and($deferred->checked_up_by)->toBeNull()
        ->and($deferred->timeline()->where('action', DonationAction::PassedPhysicalExamination)->count())->toBe(1)
        ->and(Donor::query()->findOrFail($this->donor->getKey())->deferral_status)->not->toBe($this->donor->deferral_status);
});

it('refuses to defer for a stage not passed yet, or an attempt that has ended (R4.1)', function (): void {
    $attempt = attemptPassing(1);

    expect(fn () => app(CorrectDonationStageAction::class)->defer($attempt, DonationAction::PassedPhysicalExamination, DeferralSeverity::Temporary, 'Early.', $this->staff, $attempt->version))
        ->toThrow(ValidationException::class, 'not been passed yet');
});

it('replaces the donor\'s recorded blood type when the initial screening finds another, and keeps the old one in the audit trail (R4.1, B29)', function (): void {
    (new AuditActionTypeSeeder)->run();

    // The donor is on record as O+; the screening finds A-.
    $attempt = attemptPassing(3);
    $versionBefore = $this->donor->fresh()->version;
    $screened = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInitialScreening,
        ['screened_by' => ppl('Nurse Screen'), 'blood_group' => 'A-', 'hemoglobin' => '14.5'],
        $this->staff,
        baseVersion: $attempt->version,
    );

    $donor = $this->donor->fresh();
    $audit = Audit::query()->where('subject_type', 'donors')->where('subject_id', $donor->getKey())->sole();

    expect($screened->blood_type)->toBe('A')->and($screened->rh_factor)->toBe('NEGATIVE')
        ->and($donor->blood_type)->toBe('A')->and($donor->rh_factor)->toBe('NEGATIVE')
        ->and($donor->version)->toBe($versionBefore + 1)
        ->and($audit->details)->toMatchArray(['from' => 'O+', 'to' => 'A-']);
});

it('changes nothing on the donor\'s record when the screening finds the type already on it (R4.1, B29)', function (): void {
    (new AuditActionTypeSeeder)->run();

    $attempt = attemptPassing(3);
    $versionBefore = $this->donor->fresh()->version;

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInitialScreening,
        ['screened_by' => ppl('Nurse Screen'), 'blood_group' => 'O+', 'hemoglobin' => '14.5'],
        $this->staff,
        baseVersion: $attempt->version,
    );

    expect($this->donor->fresh()->version)->toBe($versionBefore)
        ->and(Audit::query()->where('subject_type', 'donors')->count())->toBe(0);
});

it('corrects the blood type of a passed initial screening, and the donor\'s record follows it (R4.1, B29)', function (): void {
    (new AuditActionTypeSeeder)->run();

    $attempt = attemptPassing(4);

    $corrected = correct($attempt, DonationAction::PassedInitialScreening, [
        'screened_by' => ppl('Nurse Screen'),
        'hemoglobin' => '14.5',
        'blood_group' => 'B+',
        'reason' => 'Typed the wrong type.',
    ]);

    $entry = $corrected->timeline()->where('action', DonationAction::StageCorrected)->sole();
    $donor = $this->donor->fresh();

    expect($corrected->blood_type)->toBe('B')->and($corrected->rh_factor)->toBe('POSITIVE')
        ->and($corrected->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy)
        ->and($entry->details['changes'])->toBe(['blood_group' => ['from' => 'O+', 'to' => 'B+']])
        ->and($donor->blood_type)->toBe('B')->and($donor->rh_factor)->toBe('POSITIVE')
        ->and(Audit::query()->where('subject_type', 'donors')->sole()->details)->toMatchArray(['from' => 'O+', 'to' => 'B+']);
});

it('keeps the type the facility asked for when a screening is corrected: another is a change of target (R4.1, B29)', function (): void {
    (new AuditActionTypeSeeder)->run();

    $donor = T::donor(T::profile('Untyped'));
    $donor->update(['blood_type' => null, 'rh_factor' => null]);

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $this->bank,
        actor: $this->staff,
        walkinIntendedBsfId: T::facility('Destination Bank')->bsf_id,
        walkinCollectionPath: 'QUARANTINED',
        walkinBloodGroup: 'B+',
    );

    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, examData()],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        [DonationAction::PassedInitialScreening, ['screened_by' => ppl('Nurse Screen'), 'hemoglobin' => '14.5']],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, $this->staff, baseVersion: $attempt->version);
    }

    expect($attempt->blood_type)->toBe('B')
        ->and(fn () => correct($attempt, DonationAction::PassedInitialScreening, ['screened_by' => ppl('Nurse Screen'), 'hemoglobin' => '14.5', 'blood_group' => 'O-', 'reason' => 'Looked wrong.']))
        ->toThrow(ValidationException::class, 'change the target first');
});
