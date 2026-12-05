<?php

use App\Actions\RecordDonationDeferralAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

beforeEach(function (): void {
    Filament::setTenant(null);
});

afterEach(function (): void {});

function phlebotomyData(): array
{
    return [
        'collected_by' => ppl('Phlebotomist'),
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'component' => 'WHOLE_BLOOD',
        'anticoagulant' => 'CPDA_1',
        'collection_path' => 'PROCESSING',
        'volume_ml' => 450,
        'min_temp_c' => 1,
        'max_temp_c' => 6,
        'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
    ];
}

function walkToPhlebotomyForLifecycle(DonationAttempt $attempt, BsfStaffAccount $staff): DonationAttempt
{
    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, [
            'examined_by' => ppl('Dr Examiner'),
            'blood_pressure_mmhg' => '120/80',
            'temperature_c' => '36.5',
            'pulse_rate_bpm' => 72,
            'weight_kg' => '60.50',
        ]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        [DonationAction::PassedInitialScreening, [
            'screened_by' => ppl('Nurse Screen'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'hemoglobin' => '14.5',
        ]],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle(
            $attempt,
            $action,
            $data,
            $staff,
            baseVersion: $attempt->version,
        );
    }

    return $attempt;
}

it('starts an attempt for a donor at a blood bank and logs APPLIED', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank, BsfStaffRole::Staff->value);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingInterview)
        ->and($attempt->donor_id)->toBe($donor->id)
        ->and($attempt->blood_bank_id)->toBe($bank->id)
        ->and($attempt->created_by)->toBe($staff->id)
        ->and($attempt->version)->toBe(1);

    $entry = $attempt->timeline()->first();

    expect($entry)->not->toBeNull()
        ->and($entry->action)->toBe(DonationAction::Applied)
        ->and($entry->description)->toBe(DonationAction::Applied->getLabel())
        ->and($entry->recorded_by)->toBe($staff->id)
        ->and($entry->details['target'])->toBe(['type' => 'WALK_IN_CURRENT_FACILITY']);
});

it('rejects a second attempt while the donor has an open one', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff))
        ->toThrow(ValidationException::class, 'not available for a donation attempt');
});

it('rejects starting an attempt when the actor is not blood bank staff', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    $staff = T::staff($user, $station);

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $station, $staff))
        ->toThrow(AuthorizationException::class);
});

it('rejects starting an attempt at a bank the actor does not belong to', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $homeBank = T::facility('Home Blood Bank');
    $otherBank = T::facility('Other Blood Bank');
    $staff = T::staff($user, $homeBank);

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $otherBank, $staff))
        ->toThrow(AuthorizationException::class);
});

it('rejects suspended staff from starting an attempt', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);
    $staff->update(['suspended' => true]);

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff))
        ->toThrow(AuthorizationException::class);
});

it('allows a fresh attempt once the previous one ended', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::DonorCancelled,
        ['outcome_notes' => 'Donor left'],
        $staff,
        baseVersion: $attempt->version,
    );

    $second = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    expect($second->status)->toBe(DonationAttemptStatus::WaitingInterview)
        ->and(DonationAttempt::query()->count())->toBe(2);
});

it('walks the full pipeline to DONATED and mints the whole-blood unit atomically', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Dr Interviewer')],
        $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($attempt->interviewed_by)->toBe('DR INTERVIEWER');

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedPhysicalExamination,
        [
            'examined_by' => ppl('Dr Examiner'),
            'blood_pressure_mmhg' => '120/80',
            'temperature_c' => '36.5',
            'pulse_rate_bpm' => 72,
            'weight_kg' => '60.50',
        ],
        $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingCheckup)
        ->and($attempt->blood_pressure_mmhg)->toBe('120/80')
        ->and($attempt->temperature_c)->toBe('36.5')
        ->and($attempt->pulse_rate_bpm)->toBe(72)
        ->and($attempt->weight_kg)->toBe('60.50');

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedCheckup,
        ['checked_up_by' => ppl('Dr Checkup')],
        $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingInitialScreening)
        ->and($attempt->checked_up_by)->toBe('DR CHECKUP');

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInitialScreening,
        [
            'screened_by' => ppl('Nurse Screen'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'hemoglobin' => '14.5',
        ],
        $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy)
        ->and($attempt->blood_type)->toBe('O')
        ->and($attempt->rh_factor)->toBe('POSITIVE')
        ->and($attempt->hemoglobin)->toBe('14.5');

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Donated,
        phlebotomyData(),
        $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->status)->toBe(DonationAttemptStatus::Donated)
        ->and($attempt->ended_at)->not->toBeNull()
        ->and($attempt->collected_blood_id)->not->toBeNull()
        ->and($attempt->collected_by)->toBe('PHLEBOTOMIST')
        ->and($attempt->version)->toBe(6);

    $unit = BloodUnit::query()
        ->where('serial_number', $attempt->collected_blood_id)
        ->firstOrFail();

    expect($unit->type)->toBe('O')
        ->and($unit->rh_factor)->toBe('POSITIVE')
        ->and($unit->component)->toBe('WHOLE_BLOOD')
        ->and($unit->anticoagulant)->toBe('CPDA_1')
        ->and($unit->status)->toBe(BloodUnitStatus::Processing)
        ->and($unit->kept_by_verified_bsf)->toBe($bank->id)
        ->and($unit->source_bsf_id)->toBe($bank->bsf_id)
        ->and($unit->donor_id)->toBe($donor->id)
        ->and($unit->root_id)->toBe($unit->serial_number)
        ->and($unit->current_approx_volume_ml)->toBe(450)
        // patient_directed is asserted as absent rather than false: there is no
        // such column in the migrations, no cast on the model, and no writer
        // anywhere in app/. The retired v13 spec noted the field was consolidated
        // onto blood_requests when `transfusions` was dropped, so it reads null
        // and the intended recipient is carried by request_id instead.
        ->and($unit->patient_directed)->toBeNull();

    expect($attempt->timeline()->count())->toBe(6);

    $collected = $unit->timeline()->firstOrFail();

    // No actor assertion: decisions.md records blood_unit_timeline.actor as removed
    // entirely, recorded_by being sufficient for lab-side work. The column does
    // not exist, so $collected->actor reads null.
    expect($collected->action)->toBe(BloodUnitAction::Collected)
        ->and($collected->bsf_verified_id_at_time)->toBe($bank->id)
        ->and($collected->recorded_by)->toBe($staff->id);
});

it('rejects recording a stage that is not next in the pipeline', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedCheckup,
        ['checked_up_by' => ppl('Dr Checkup')],
        $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class, 'not at the expected stage');
});

it('defers an attempt with outcome notes and then blocks further stages', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        ['outcome_notes' => 'Low hemoglobin', 'severity' => 'TEMPORARY', 'interviewed_by' => ppl('Dr I')],
        $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($attempt->ended_at)->not->toBeNull()
        ->and($attempt->outcome_notes)->toBe('Low hemoglobin');

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(),
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Dr X')],
        $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class, 'already been completed');
});

it('requires outcome notes to terminalize an attempt', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        [],
        $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);
});

it('rejects a stage write when the base version is stale', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);
    $attempt->forceFill(['version' => 5])->save();

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(),
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Dr X')],
        $staff,
        baseVersion: 1,
    ))->toThrow(ValidationException::class, 'modified by another user');
});

it('rejects a stage write when the actor does not hold the attempt', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bankA = T::facility('Bank A');
    $bankB = T::facility('Bank B');
    $staffA = T::staff(T::user(T::profile('A')), $bankA);
    $staffB = T::staff($user, $bankB);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bankA, $staffA);

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(),
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Dr X')],
        $staffB,
        baseVersion: $attempt->version,
    ))->toThrow(AuthorizationException::class);
});

it('does not write a blood unit or advance the attempt when phlebotomy data is invalid', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, [
            'examined_by' => ppl('Dr Examiner'),
            'blood_pressure_mmhg' => '120/80',
            'temperature_c' => '36.5',
            'pulse_rate_bpm' => 72,
            'weight_kg' => '60.50',
        ]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        [DonationAction::PassedInitialScreening, [
            'screened_by' => ppl('Nurse Screen'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'hemoglobin' => '14.5',
        ]],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle(
            $attempt,
            $action,
            $data,
            $staff,
            baseVersion: $attempt->version,
        );
    }

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy);

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(),
        DonationAction::Donated,
        ['collected_by' => ppl('Phlebotomist')],
        $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy)
        ->and(BloodUnit::query()->count())->toBe(0);
});

it('rejects invalid phlebotomy cross-fields without writing a unit', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);
    $attempt = walkToPhlebotomyForLifecycle(
        app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff),
        $staff,
    );

    foreach ([
        ['volume_ml' => 1001],
        ['min_temp_c' => 7],
        ['min_temp_c' => 0],
        ['max_temp_c' => 7],
        ['blood_type' => 'A'],
    ] as $overrides) {
        expect(fn () => app(RecordDonationStageAction::class)->handle(
            $attempt->fresh(),
            DonationAction::Donated,
            [...phlebotomyData(), ...$overrides],
            $staff,
            baseVersion: $attempt->version,
        ))->toThrow(ValidationException::class);

        expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy)
            ->and(BloodUnit::query()->count())->toBe(0);
    }
});

it('rejects blank deferral and cancellation reasons', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    expect(fn () => app(RecordDonationDeferralAction::class)->handle(
        $attempt,
        DeferralSeverity::Temporary,
        '   ',
        $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(),
        DonationAction::DonorCancelled,
        ['outcome_notes' => '   '],
        $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview)
        ->and($attempt->fresh()->version)->toBe(1)
        ->and($attempt->timeline()->count())->toBe(1)
        ->and($donor->fresh()->deferral_status)->toBeNull()
        ->and($donor->fresh()->deferral_source_attempt_id)->toBeNull();
});

it('mirrors a temporary defer onto the donor row with a 90-day hold', function (): void {
    $this->travelTo('2026-01-01 10:00:00', function (): void {
        $profile = T::profile();
        $user = T::user($profile);
        $donor = T::donor($profile);
        $bank = T::facility('Ormoc Blood Bank');
        $staff = T::staff($user, $bank);

        $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

        app(RecordDonationStageAction::class)->handle(
            $attempt,
            DonationAction::Deferred,
            ['outcome_notes' => 'Low hemoglobin', 'severity' => 'TEMPORARY', 'interviewed_by' => ppl('Dr I')],
            $staff,
            baseVersion: $attempt->version,
        );

        $fresh = $donor->fresh();

        expect($fresh->deferral_status)->toBe(DeferralSeverity::Temporary)
            ->and($fresh->deferred_until?->toDateString())->toBe('2026-04-01');
    });
});

it('mirrors an indefinite defer onto the donor row with no expiry date', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        ['outcome_notes' => 'Reactive test history', 'severity' => 'INDEFINITE', 'interviewed_by' => ppl('Dr I')],
        $staff,
        baseVersion: $attempt->version,
    );

    $fresh = $donor->fresh();

    expect($fresh->deferral_status)->toBe(DeferralSeverity::Indefinite)
        ->and($fresh->deferred_until)->toBeNull();
});

it('mirrors a permanent defer onto the donor row with no expiry date', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        ['outcome_notes' => 'Never eligible', 'severity' => 'PERMANENT', 'interviewed_by' => ppl('Dr I')],
        $staff,
        baseVersion: $attempt->version,
    );

    $fresh = $donor->fresh();

    expect($fresh->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($fresh->deferred_until)->toBeNull();
});

it('leaves the donor deferral untouched when a cancelled attempt ends', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $donor->update(['deferral_status' => 'TEMPORARY', 'deferred_until' => '2026-05-05']);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::DonorCancelled,
        ['outcome_notes' => 'Donor left'],
        $staff,
        baseVersion: $attempt->version,
    );

    $fresh = $donor->fresh();

    expect($fresh->deferral_status)->toBe(DeferralSeverity::Temporary)
        ->and($fresh->deferred_until?->toDateString())->toBe('2026-05-05');
});

it('leaves the donor deferral untouched after a successful donation', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, [
            'examined_by' => ppl('Dr Examiner'),
            'blood_pressure_mmhg' => '120/80',
            'temperature_c' => '36.5',
            'pulse_rate_bpm' => 72,
            'weight_kg' => '60.50',
        ]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        [DonationAction::PassedInitialScreening, [
            'screened_by' => ppl('Nurse Screen'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'hemoglobin' => '14.5',
        ]],
        [DonationAction::Donated, phlebotomyData()],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle(
            $attempt,
            $action,
            $data,
            $staff,
            baseVersion: $attempt->version,
        );
    }

    $fresh = $donor->fresh();

    expect($attempt->status)->toBe(DonationAttemptStatus::Donated)
        ->and($fresh->deferral_status)->toBeNull()
        ->and($fresh->deferred_until)->toBeNull();
});

it('dates a collected unit from its collection time and the anticoagulant, ignoring any date sent (R4.1)', function (string $anticoagulant, int $days): void {
    $profile = T::profile();
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user($profile), $bank);
    $attempt = walkToPhlebotomyForLifecycle(app(StartDonationAttemptAction::class)->handle(T::donor($profile), $bank, $staff), $staff);

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Donated,
        [...phlebotomyData(), 'anticoagulant' => $anticoagulant, 'expiration' => now()->addYear()->format('Y-m-d H:i')],
        $staff,
        baseVersion: $attempt->version,
    );

    $unit = BloodUnit::query()->where('serial_number', $attempt->collected_blood_id)->firstOrFail();

    expect($unit->expiration->toDateTimeString())->toBe($unit->collection->copy()->addDays($days)->toDateTimeString());
})->with([['CPDA_1', 35], ['CPD', 21], ['ACD', 21]]);
