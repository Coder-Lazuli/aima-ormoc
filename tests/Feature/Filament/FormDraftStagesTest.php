<?php

use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfStaffRole;
use App\Enums\DonationAction;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Models\FormDraft;
use App\Services\Drafts\FormDrafts;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R8.4 (drafted, B183) — the stage slide-over of a donation attempt keeps what was entered when Next passes the Result step and
| when it is closed, for that person, 24 hours, until the attempt moves on to another stage. It never keeps the time.
*/

beforeEach(function (): void {
    $this->staffUser = T::user(T::profile('System'));
    $this->tenant = T::facility('Ormoc Blood Bank');
    $this->bank = $this->tenant;
    T::staff($this->staffUser, $this->tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($this->staffUser);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

function stageDraftStaff(): BsfStaffAccount
{
    return Filament::auth()->user()->bsfStaffAccount;
}

/** An attempt that has passed the interview and waits for the examination. */
function stageDraftExamination(): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(donor: T::donor(T::profile('Donor')), bloodBank: Filament::getTenant(), actor: stageDraftStaff());

    return app(RecordDonationStageAction::class)->handle($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')], stageDraftStaff(), baseVersion: $attempt->version);
}

function stageDraftValues(array $over = []): array
{
    return ['blood_pressure_systolic' => 118, 'blood_pressure_diastolic' => 76, 'temperature_c' => 36.9, 'pulse_rate_bpm' => 81, 'weight_kg' => 64.5, ...$over];
}

function stageDraftOf(DonationAttempt $attempt, string $stage = 'WAITING_EXAMINATION'): ?array
{
    return app(FormDrafts::class)->find(Auth::guard('facility')->user(), 'bsf:'.Filament::getTenant()->getKey(), 'record-stage:'.$attempt->getKey().':'.$stage)?->data;
}

it('keeps the measurements when Next passes the Result step, never the time, and fills them in when the slide-over opens again (R8.4)', function (): void {
    $attempt = stageDraftExamination();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(['examined_by' => ppl('Dr Examiner'), 'when' => 'earlier', 'occurred_at' => now()->subMinutes(5)->format('Y-m-d H:i'), ...stageDraftValues()])
        ->goToNextWizardStep();

    expect(stageDraftOf($attempt))->toMatchArray(['temperature_c' => '36.9', 'pulse_rate_bpm' => '81', 'blood_pressure_systolic' => '118'])
        ->and(stageDraftOf($attempt))->not->toHaveKeys(['when', 'occurred_at', 'draft_for']);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertSchemaStateSet(fn (array $state): bool => (string) $state['temperature_c'] === '36.9' && (string) $state['pulse_rate_bpm'] === '81' && $state['when'] === 'now')
        ->assertNotified('Your unfinished entry was restored');
});

it('keeps what was entered when the slide-over is closed, and nothing when it was not touched (R8.4)', function (): void {
    $attempt = stageDraftExamination();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->call('unmountAction');

    expect(FormDraft::query()->count())->toBe(0);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(stageDraftValues(['pulse_rate_bpm' => 90]))
        ->call('unmountAction');

    expect(stageDraftOf($attempt))->toMatchArray(['pulse_rate_bpm' => '90']);
});

it('keeps a stage draft 24 hours, not seven days (R8.4)', function (): void {
    $attempt = stageDraftExamination();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(stageDraftValues())
        ->goToNextWizardStep();

    expect(FormDraft::query()->sole()->expires_at->between(now()->addHours(23), now()->addHours(24)->addMinute()))->toBeTrue();

    $this->travel(25)->hours();

    expect(stageDraftOf($attempt))->toBeNull();
});

it('deletes the draft the moment the stage is recorded, by this page or by anyone else (R8.4)', function (): void {
    $attempt = stageDraftExamination();
    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(['examined_by' => ppl('Dr Examiner'), ...stageDraftValues()])
        ->goToNextWizardStep();

    expect(stageDraftOf($attempt))->not->toBeNull();

    $page->callMountedAction();

    expect($attempt->fresh()->status->value)->toBe('WAITING_CHECKUP')
        ->and(FormDraft::query()->count())->toBe(0);

    // Somebody else records the next stage while a draft of it is waiting.
    $next = $attempt->fresh();
    Livewire::test(ViewDonationAttempt::class, ['record' => $next->getKey()])
        ->mountAction('recordNext')
        ->setActionData(['checked_up_by' => ppl('Dr Checkup'), 'result' => 'failed', 'severity' => 'TEMPORARY', 'amount' => 3, 'unit' => 'months', 'outcome_notes' => 'Unwell'])
        ->call('unmountAction');

    expect(stageDraftOf($next, 'WAITING_CHECKUP'))->not->toBeNull();

    app(RecordDonationStageAction::class)->handle($next, DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Else')], stageDraftStaff(), baseVersion: $next->version);

    expect(FormDraft::query()->count())->toBe(0);
});

it('does not keep a draft for a form that was submitted, when it is closed after the write (R8.4)', function (): void {
    $attempt = stageDraftExamination();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['examined_by' => ppl('Dr Examiner'), ...stageDraftValues()]);

    expect($attempt->fresh()->status->value)->toBe('WAITING_CHECKUP')
        ->and(FormDraft::query()->count())->toBe(0);
});

it('leaves out of a restored draft a person who cannot be chosen now (R8.4, R3.8)', function (): void {
    $attempt = stageDraftExamination();
    $person = FacilityPersonnel::factory()->create(['bsf_verified_id' => $this->tenant->id, 'created_by' => stageDraftStaff()->id, 'last_name' => 'Examiner', 'first_name' => 'Dr']);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(['examined_by' => 'p:'.$person->getKey(), ...stageDraftValues()])
        ->goToNextWizardStep();

    $person->update(['blocked_at' => now()]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertSchemaStateSet(fn (array $state): bool => ($state['examined_by'] ?? null) !== 'p:'.$person->getKey() && (string) $state['pulse_rate_bpm'] === '81');
});

it('lets the type the target fixed stand over a restored blood type (R8.4, R4.1, B29)', function (): void {
    $attempt = stageDraftExamination();
    $attempt->donor->update(['blood_type' => null, 'rh_factor' => null]);
    $attempt = app(RecordDonationStageAction::class)->handle($attempt, DonationAction::PassedPhysicalExamination, ['examined_by' => ppl('Dr Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5', 'pulse_rate_bpm' => 72, 'weight_kg' => '60.50'], stageDraftStaff(), baseVersion: $attempt->version);
    $attempt = app(RecordDonationStageAction::class)->handle($attempt, DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')], stageDraftStaff(), baseVersion: $attempt->version);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(['screened_by' => ppl('Nurse Screen'), 'blood_group' => 'AB-', 'hemoglobin' => 14.1])
        ->goToNextWizardStep();

    expect(stageDraftOf($attempt, 'WAITING_INITIAL_SCREENING'))->toMatchArray(['blood_group' => 'AB-', 'hemoglobin' => '14.1']);

    $attempt->update(['walkin_blood_type' => 'B', 'walkin_rh_factor' => 'POSITIVE']);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertSchemaStateSet(fn (array $state): bool => $state['blood_group'] === 'B+' && (string) $state['hemoglobin'] === '14.1');
});

it('shows one person\'s stage draft to nobody else (R8.4)', function (): void {
    $attempt = stageDraftExamination();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(stageDraftValues())
        ->goToNextWizardStep();

    $colleague = T::user(T::profile('Second', 'Staff'));
    T::staff($colleague, $this->tenant, BsfStaffRole::Staff->value);
    Auth::guard('facility')->login($colleague);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertNotNotified('Your unfinished entry was restored');
});

it('discards the draft from the slide-over on request (R8.4)', function (): void {
    $attempt = stageDraftExamination();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->setActionData(stageDraftValues())
        ->goToNextWizardStep();

    expect(FormDraft::query()->count())->toBe(1);

    $page->callAction(TestAction::make('discardActionDraft')->schemaComponent('stageDraftActions', schema: 'mountedActionSchema0'));

    expect(FormDraft::query()->count())->toBe(0);
});
