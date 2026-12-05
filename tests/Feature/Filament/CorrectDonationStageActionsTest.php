<?php

use App\Actions\CorrectDonationStageAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfStaffRole;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\RelationManagers\TimelineRelationManager;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.1 (drafted) — the attempt's page lets staff correct a result recorded as passed while the attempt is open: its values
| with others that pass, or a deferral when it should not have passed. The write is CorrectDonationStageAction.
*/

beforeEach(function (): void {
    $this->staff = T::user(T::profile('System'));
    $this->tenant = T::facility('Ormoc Blood Bank');
    $this->account = T::staff($this->staff, $this->tenant, BsfStaffRole::Administrator->value);
    $this->donor = T::donor(T::profile());

    Auth::guard('facility')->login($this->staff);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

/** A correction button of the attempt's page: it sits in the Stage results of the page's infolist. */
function correctAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('donation-details.'.$name.'Actions', schema: 'infolist');
}

/** The correction buttons the attempt's page shows now, by name (a hidden button is not in the page at all). */
function offeredCorrections(DonationAttempt $attempt): array
{
    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->instance();

    return collect($page->getSchema('infolist')->getFlatComponents(withActions: true))
        ->filter(fn ($component): bool => $component instanceof Actions)
        ->map(fn ($component): string => (string) str((string) $component->getKey())->afterLast('.')->beforeLast('Actions'))
        ->values()
        ->all();
}

/** An attempt at the blood bank that has passed the first $stages stages (1 interview, 2 examination, 3 checkup). */
function attemptAtStage(int $stages): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(test()->donor, test()->tenant, test()->account);

    $steps = [
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, ['examined_by' => ppl('Dr Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5', 'pulse_rate_bpm' => 72, 'weight_kg' => '60.50']],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
    ];

    foreach (array_slice($steps, 0, $stages) as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, test()->account, baseVersion: $attempt->version);
    }

    return $attempt;
}

it('offers Correct under each stage that has been passed, and under no other (R4.1)', function (): void {
    $attempt = attemptAtStage(2);

    expect(offeredCorrections($attempt))->toBe(['correctInterview', 'correctExamination']);
});

it('shows Correct disabled, with the reason, once the attempt has ended (R4.1)', function (): void {
    $attempt = attemptAtStage(2);
    app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'Left.'], $this->account, baseVersion: $attempt->version);

    expect(offeredCorrections($attempt))->toBe(['correctInterview', 'correctExamination'])
        ->and(CorrectDonationStageAction::blockedReason($attempt->fresh(), DonationAction::PassedInterview))->not->toBeNull();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionDisabled(correctAction('correctInterview'));
});

it('opens the correction with the values as recorded (R4.1)', function (): void {
    $attempt = attemptAtStage(2);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction(correctAction('correctExamination'))
        ->assertSchemaStateSet([
            'result' => 'passed',
            'examined_by' => ppl('DR EXAMINER'),
            'blood_pressure_systolic' => 120,
            'blood_pressure_diastolic' => 80,
            'temperature_c' => 36.5,
            'pulse_rate_bpm' => 72,
            'weight_kg' => 60.5,
        ]);
});

it('corrects a stage\'s values from the page and says so in the history (R4.1)', function (): void {
    $attempt = attemptAtStage(2);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction(correctAction('correctExamination'), [
            'result' => 'passed',
            'examined_by' => ppl('Dr Examiner'),
            'blood_pressure_systolic' => 118,
            'blood_pressure_diastolic' => 76,
            'temperature_c' => 36.5,
            'pulse_rate_bpm' => 72,
            'weight_kg' => 65,
            'reason' => 'Typed the wrong weight.',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Result corrected');

    $fresh = $attempt->fresh();

    expect((float) $fresh->weight_kg)->toBe(65.0)
        ->and($fresh->blood_pressure_mmhg)->toBe('118/76')
        ->and($fresh->status)->toBe(DonationAttemptStatus::WaitingCheckup);

    Livewire::test(TimelineRelationManager::class, ['ownerRecord' => $fresh, 'pageClass' => ViewDonationAttempt::class])
        ->assertSee('Result corrected')
        ->assertSee('Weight (kg): 60.50 → 65.00')
        ->assertSee('Reason: Typed the wrong weight.');
});

it('corrects the initial screening\'s blood type from the page, and the donor\'s record and the history show it (R4.1, B29)', function (): void {
    (new AuditActionTypeSeeder)->run();

    $attempt = attemptAtStage(3);
    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInitialScreening,
        ['screened_by' => ppl('Nurse Screen'), 'blood_group' => 'O+', 'hemoglobin' => '14.5'],
        test()->account,
        baseVersion: $attempt->version,
    );

    // The box starts on what the screening recorded.
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction(correctAction('correctScreening'))
        ->assertSchemaStateSet(['blood_group' => 'O+']);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction(correctAction('correctScreening'), [
            'result' => 'passed',
            'screened_by' => ppl('Nurse Screen'),
            'hemoglobin' => 14.5,
            'blood_group' => 'AB-',
            'reason' => 'Typed the wrong type.',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Result corrected');

    $fresh = $attempt->fresh();

    expect($fresh->blood_type)->toBe('AB')->and($fresh->rh_factor)->toBe('NEGATIVE')
        ->and($this->donor->fresh()->blood_type)->toBe('AB');

    Livewire::test(TimelineRelationManager::class, ['ownerRecord' => $fresh, 'pageClass' => ViewDonationAttempt::class])
        ->assertSee('Blood type: O+ → AB-');
});

it('records the initial screening result of an attempt that ended before it from the page, and says what happened to the donor\'s record (R4.1, B29)', function (): void {
    (new AuditActionTypeSeeder)->run();

    // The donor was waiting for the initial screening when the attempt ended.
    $attempt = attemptAtStage(3);
    $attempt = app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'The donor left.'], test()->account, baseVersion: $attempt->version);

    $record = TestAction::make('recordScreeningResult')->schemaComponent('donation-details.recordScreeningResultActions', schema: 'infolist');

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction($record, [
            'screened_by' => ppl('Nurse Screen'),
            'blood_group' => 'B-',
            'hemoglobin' => 13.8,
            'occurred_at' => $attempt->ended_at->format('Y-m-d H:i'),
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Result recorded');

    $fresh = $attempt->fresh();

    expect($fresh->status)->toBe(DonationAttemptStatus::DonorCancelled)
        ->and($fresh->blood_type)->toBe('B')->and($fresh->rh_factor)->toBe('NEGATIVE')
        ->and($this->donor->fresh()->blood_type)->toBe('B');

    // Recorded once: the button is there, and disabled.
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionDisabled($record);
});

it('refuses a value that would not pass, from the page (R4.1)', function (): void {
    $attempt = attemptAtStage(2);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction(correctAction('correctExamination'), [
            'result' => 'passed',
            'examined_by' => ppl('Dr Examiner'),
            'blood_pressure_systolic' => 120,
            'blood_pressure_diastolic' => 80,
            'temperature_c' => 36.5,
            'pulse_rate_bpm' => 72,
            'weight_kg' => 20,
            'reason' => 'Typo.',
        ])
        ->assertHasActionErrors(['weight_kg']);

    expect((float) $attempt->fresh()->weight_kg)->toBe(60.5)
        ->and($attempt->timeline()->where('action', DonationAction::StageCorrected)->exists())->toBeFalse();
});

it('defers the donor from the page when the stage should not have passed, naming the stage (R4.1, R4.2.4)', function (): void {
    $attempt = attemptAtStage(2);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction(correctAction('correctExamination'), [
            'result' => 'failed',
            'severity' => 'TEMPORARY',
            'amount' => 2,
            'unit' => 'weeks',
            'outcome_notes' => 'The blood pressure was too high.',
            'when' => 'now',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Donor deferred');

    $fresh = $attempt->fresh();
    $entry = $fresh->timeline()->where('action', DonationAction::Deferred)->sole();

    expect($fresh->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($entry->details['corrects'])->toBe('examination')
        ->and($fresh->blood_pressure_mmhg)->toBe('120/80');

    Livewire::test(TimelineRelationManager::class, ['ownerRecord' => $fresh, 'pageClass' => ViewDonationAttempt::class])
        ->assertSee('Corrects: Physical examination');
});

it('shows a page that has gone stale no correction, rather than overwriting the other user (R4.1)', function (): void {
    $attempt = attemptAtStage(2);
    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()]);

    // Someone else records the checkup while this page is open.
    app(RecordDonationStageAction::class)->handle($attempt->fresh(), DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Other')], $this->account, baseVersion: $attempt->fresh()->version);

    $page->mountAction(correctAction('correctExamination'))->assertActionNotMounted();

    expect(CorrectDonationStageAction::canCorrect($attempt->fresh(), DonationAction::PassedPhysicalExamination))->toBeTrue();
});

it('never shows the donor a correction of their result (R4.1)', function (): void {
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $user->donor()->firstOrFail()->id,
        'status' => DonationAttemptStatus::Deferred,
        'started_at' => '2026-10-01 09:00:00',
        'ended_at' => '2026-10-01 10:15:00',
    ]);

    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::StageCorrected,
        'details' => ['stage' => 'examination', 'reason' => 'PrivateReasonSentinel', 'changes' => ['weight_kg' => ['from' => 60, 'to' => 65]]],
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 09:30:00',
    ]);

    $visit = app(DonorSelfServiceRead::class)->visitFor($user, $attempt->id);

    expect(json_encode($visit))->not->toContain('PrivateReasonSentinel')->not->toContain('Result corrected');
});
