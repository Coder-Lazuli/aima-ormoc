<?php

use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\ProfileBlockStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ChangeDonationTarget;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ManageDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\RelationManagers\TimelineRelationManager;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Forms\Components\ComponentChoice;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\FacilityPersonnel;
use App\Services\Donations\DonationTargetService;
use App\Services\FacilityPersonnelDirectory;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Support\BloodUnitFixtures;
use Tests\Support\DonationAttemptTestSupport as T;

beforeEach(function (): void {

    $staffProfile = T::profile('System');
    $this->staff = T::user($staffProfile);
    $this->tenant = T::facility('Ormoc Blood Bank');
    T::staff($this->staff, $this->tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($this->staff);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

afterEach(function (): void {});

function attemptFilamentActor(): BsfStaffAccount
{
    return Filament::auth()->user()->bsfStaffAccount;
}

function startAttemptInPanel(): DonationAttempt
{
    $profile = T::profile('Donor');
    $donor = T::donor($profile);

    return app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: Filament::getTenant(),
        actor: attemptFilamentActor(),
    );
}

function walkToWaitingPhlebotomy(DonationAttempt $attempt): DonationAttempt
{
    $staff = attemptFilamentActor();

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

it('lists donation attempts to a blood bank staff member', function (): void {
    startAttemptInPanel();

    Livewire::test(ListDonationAttempts::class)->assertOk();
});

it('opens the queue on the attempts in progress (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ListDonationAttempts::class)
        ->assertSet('activeTab', 'in_progress')
        ->assertCanSeeTableRecords([$attempt]);
});

it('files each attempt under the tab for how it stands, and every one under All (R4.1)', function (): void {
    $ended = function (string $status): int|string {
        $attempt = startAttemptInPanel();
        $attempt->update(['status' => $status, 'ended_at' => now()]);

        return $attempt->getKey();
    };

    $inProgress = startAttemptInPanel()->getKey();
    $donated = $ended('DONATED');
    $deferred = $ended('DEFERRED');
    $byDonor = $ended('DONOR_CANCELLED');
    $byBank = $ended('BLOOD_BANK_CANCELLED');

    $inTab = fn (string $tab): array => Livewire::test(ListDonationAttempts::class)
        ->set('activeTab', $tab)
        ->instance()
        ->getTableRecords()
        ->pluck('id')
        ->all();

    expect($inTab('in_progress'))->toBe([$inProgress])
        ->and($inTab('donated'))->toBe([$donated])
        ->and($inTab('deferred'))->toBe([$deferred])
        ->and($inTab('cancelled'))->toEqualCanonicalizing([$byDonor, $byBank])
        ->and($inTab('all'))->toEqualCanonicalizing([$inProgress, $donated, $deferred, $byDonor, $byBank]);
});

it('records the next stage from the attempt page and moves the queue forward', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertActionVisible('recordNext')
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A')])
        ->assertHasNoActionErrors()
        ->assertNotified('Recorded')
        // The timeline below is its own component: it is told to read again, so the new entry shows without a reload.
        ->assertDispatched('timeline-changed');

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($attempt->fresh()->interviewed_by)->toBe('DR A')
        ->and(DonationAttemptTimeline::query()->count())->toBe(2);
});

it('offers only the stage the attempt is standing on, named for it', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    $text = donationAttemptMountedActionText(
        Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
            ->mountAction('recordNext')
    );

    expect($text)
        ->toContain('Record collection')
        ->toContain('Collected by')
        ->not->toContain('Interviewed by')
        ->not->toContain('Examined by');
});

it('records the stage at the time staff state, and refuses one in the future', function (): void {
    $attempt = startAttemptInPanel();

    // The attempt began just now, so a step can only be stated after it.
    $this->travel(30)->minutes();
    $stated = now()->subMinutes(10)->startOfMinute();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'when' => 'earlier', 'occurred_at' => $stated->format('Y-m-d H:i')])
        ->assertHasNoActionErrors();

    $entry = $attempt->fresh()->timeline()->where('action', DonationAction::PassedInterview)->firstOrFail();

    expect($entry->occured_at->equalTo($stated))->toBeTrue();

    $second = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $second->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'when' => 'earlier', 'occurred_at' => now()->addHour()->format('Y-m-d H:i')]);

    expect($second->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview);

    // and one before the attempt began
    Livewire::test(ViewDonationAttempt::class, ['record' => $second->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'when' => 'earlier', 'occurred_at' => now()->subHour()->format('Y-m-d H:i')]);

    expect($second->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview);
});

it('identifies the donor and shows the attempt date and status in the page header', function (DonationAttemptStatus $status, string $label): void {
    $attempt = startAttemptInPanel();
    $attempt->update(['status' => $status, 'started_at' => '2026-11-05 09:00:00']);

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSeeText('Nov 5, 2026')
        ->assertDontSeeText('View Donation');

    $subheading = (string) $page->instance()->getSubheading();

    expect($page->instance()->getHeading())->toBe('JUAN DONOR')
        ->and($subheading)->toContain('datetime="2026-11-05"')
        ->and($subheading)->toContain($label);
})->with([
    'waiting' => [DonationAttemptStatus::WaitingInterview, 'Waiting interview'],
    'donated' => [DonationAttemptStatus::Donated, 'Donated'],
    'deferred' => [DonationAttemptStatus::Deferred, 'Deferred'],
    'donor cancellation' => [DonationAttemptStatus::DonorCancelled, 'Cancelled by donor'],
    'facility cancellation' => [DonationAttemptStatus::BloodBankCancelled, 'Cancelled by blood service facility'],
]);

it('shows the donor, visit status and destination on the attempt', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSeeText($attempt->donor->profile->full_name)
        ->assertSeeText($attempt->status->getLabel())
        ->assertSeeText('This blood bank');
});

it('makes the recorded history accessible from the attempt', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSeeText('History');

    Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $attempt,
        'pageClass' => ViewDonationAttempt::class,
    ])->assertSeeText($attempt->timeline()->firstOrFail()->action->getLabel());
});

it('shows each recorded stage as it was recorded, with when it happened, and does not offer it again', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSee('DR INTERVIEWER')
        ->assertSee('Stage results')
        ->assertSee('When');

    // the only stage left to record is the collection
    $text = donationAttemptMountedActionText(
        Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext')
    );

    expect($text)->not->toContain('Interviewed by');
});

it('keeps a stage unwritten when another user moved the attempt on mid-page (R4.1 OCC)', function (): void {
    $attempt = startAttemptInPanel();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful();

    // Someone else advances the attempt while this page is open. The page reads the attempt
    // afresh and asks for the stage it is standing on now, so a submit written for the stage
    // it was opened on is refused and writes nothing.
    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Recorded elsewhere')],
        attemptFilamentActor(),
        baseVersion: $attempt->version,
    );

    $page->callAction('recordNext', ['interviewed_by' => ppl('Dr A')]);

    expect($attempt->fresh()->interviewed_by)->toBe('RECORDED ELSEWHERE')
        ->and($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and(DonationAttemptTimeline::query()->where('donation_attempt_id', $attempt->getKey())->count())->toBe(2);
});
it('shows the outcome and disables every way to record, with a reason, once a donation has ended (B92)', function (): void {
    $attempt = startAttemptInPanel();

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'outcome_notes' => 'Donor unwell', 'interviewed_by' => ppl('Dr I')],
        attemptFilamentActor(),
        baseVersion: $attempt->version,
    );

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSeeText('Ended')
        ->assertSeeText('Donor unwell')
        // The stage actions are gone with the pipeline; the ways out go with it too.
        ->assertActionHidden('recordNext')
        ->assertActionHidden('changeTarget')
        ->assertActionHidden('cancelByDonor')
        ->assertActionHidden('cancelByBank');
});

it('hides the stage actions and the kebab once the donation is recorded, and shows the status badge (B92)', function (): void {
    $attempt = startAttemptInPanel();
    $attempt->update(['status' => DonationAttemptStatus::Donated, 'ended_at' => now()]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertActionHidden('recordNext')
        ->assertActionHidden('changeTarget')
        ->assertActionHidden('cancelByDonor')
        ->assertActionHidden('cancelByBank')
        ->assertSeeText('Donated');
});

it('defers a queued attempt from the workflow, as a failed result of its stage (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'result' => 'failed', 'severity' => 'TEMPORARY', 'amount' => 3, 'unit' => 'months', 'outcome_notes' => 'Donor unwell'])
        ->assertHasNoActionErrors();

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($attempt->fresh()->outcome_notes)->toBe('Donor unwell');
});

it('completes the collection from the attempt page and mints the blood unit', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'collected_by' => ppl('Phlebotomist'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'anticoagulant' => 'CPDA_1',
            'collection_path' => 'PROCESSING',
            'volume_ml' => 450,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
        ])
        ->assertHasNoActionErrors();

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::Donated)
        ->and(BloodUnit::query()->count())->toBe(1);
});

it('keeps the collection notes on the unit\'s collected entry, not on the attempt, and none when there are none (R4.1)', function (): void {
    $with = walkToWaitingPhlebotomy(startAttemptInPanel());
    $without = walkToWaitingPhlebotomy(startAttemptInPanel());
    $collection = [
        'collected_by' => ppl('Phlebotomist'),
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'anticoagulant' => 'CPDA_1',
        'collection_path' => 'PROCESSING',
        'volume_ml' => 450,
        'min_temp_c' => 1,
        'max_temp_c' => 6,
    ];

    Livewire::test(ViewDonationAttempt::class, ['record' => $with->getKey()])
        ->callAction('recordNext', $collection + ['collection_notes' => '  Slow draw, 12 minutes.  '])
        ->assertHasNoActionErrors();
    Livewire::test(ViewDonationAttempt::class, ['record' => $without->getKey()])
        ->callAction('recordNext', $collection + ['collection_notes' => '   '])
        ->assertHasNoActionErrors();

    $collectedNotes = fn (DonationAttempt $attempt) => BloodUnit::query()
        ->findOrFail($attempt->fresh()->collected_blood_id)
        ->timeline()
        ->where('action', BloodUnitAction::Collected)
        ->value('notes');

    expect($collectedNotes($with))->toBe('Slow draw, 12 minutes.')
        ->and($collectedNotes($without))->toBeNull()
        // The attempt's outcome notes stay the reason for a deferral or a cancellation.
        ->and($with->fresh()->outcome_notes)->toBeNull();
});

it('can quarantine a collected unit at phlebotomy', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'collected_by' => ppl('Phlebotomist'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'anticoagulant' => 'CPDA_1',
            'collection_path' => 'PROCESSING',
            'volume_ml' => 450,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
            'collection_path' => 'QUARANTINED',
        ])
        ->assertHasNoActionErrors();

    expect(BloodUnit::query()->first()->status)->toBe(BloodUnitStatus::Quarantined);
});
/**
 * Starts an attempt toward a request for a donor whose blood type is on record, as if the type had only been
 * found at screening: intake refuses a typed donor a request of another type, so the type is held back until
 * the attempt exists. These tests are about what happens once the two disagree.
 */
function startTowardRequest(Donor $donor, BloodRequest $request): DonationAttempt
{
    $type = [$donor->blood_type, $donor->rh_factor];
    $donor->update(['blood_type' => null, 'rh_factor' => null]);

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: Filament::getTenant(),
        actor: attemptFilamentActor(),
        requestId: $request->id,
    );

    $donor->update(['blood_type' => $type[0], 'rh_factor' => $type[1]]);

    return $attempt;
}
/**
 * R4.2.1: an attempt bound to a request, standing at the collection decision.
 *
 * @param  list<string>  $openComponents
 */
function requestedAttemptAtPhlebotomy(array $openComponents = ['WHOLE_BLOOD']): DonationAttempt
{
    $request = T::request(Filament::getTenant(), attemptFilamentActor());

    foreach ($openComponents as $component) {
        T::requestUnit($request, $component);
    }

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Donor')),
        bloodBank: Filament::getTenant(),
        actor: attemptFilamentActor(),
        requestId: $request->id,
    );

    return walkToWaitingPhlebotomy($attempt);
}

/** The currently mounted action's text, using Filament's public modal accessor. */
function donationAttemptMountedActionText(Testable $testable): string
{
    $text = html_entity_decode(strip_tags($testable->getMountedActionModalHtml()), ENT_QUOTES, 'UTF-8');

    return trim((string) preg_replace('/\s+/', ' ', $text));
}

it('breaks the open-slot need down per exact component at collection', function (): void {
    $attempt = requestedAttemptAtPhlebotomy(['WHOLE_BLOOD', 'PACKED_RBC', 'PACKED_RBC', 'PLATELETS']);

    $text = donationAttemptMountedActionText(
        Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext')
    );

    expect($text)
        ->toContain('Whole blood 1 more unit needed')
        ->toContain('Packed RBC 2 more units needed')
        ->toContain('Platelets 1 more unit needed');
});

it('offers both collection paths when the request needs whole blood and a component', function (): void {
    $attempt = requestedAttemptAtPhlebotomy(['WHOLE_BLOOD', 'PACKED_RBC']);

    // R4.2.1: a choice only between what is actually possible, so the impossible path is
    // never offered and never has to be refused on submit.
    $text = donationAttemptMountedActionText(
        Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext')
    );

    expect($text)->toContain('Process into components')->toContain('Keep as whole blood');
});

it('offers only the processing path when no whole-blood slot is open', function (): void {
    $attempt = requestedAttemptAtPhlebotomy(['PACKED_RBC']);

    $text = donationAttemptMountedActionText(
        Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext')
    );

    expect($text)
        ->toContain('Packed RBC 1 more unit needed')
        ->toContain('Process into components')
        ->not->toContain('Keep as whole blood');
});

it('offers only the quarantine path when only a whole-blood slot is open, and preselects it', function (): void {
    $attempt = requestedAttemptAtPhlebotomy(['WHOLE_BLOOD']);

    $testable = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext');

    $text = donationAttemptMountedActionText($testable);

    expect($text)->toContain('Keep as whole blood')->not->toContain('Process into components');

    // A quarantine-only request must preselect it, or it would submit a path that is not on offer.
    $testable->assertActionDataSet(['collection_path' => BloodUnitStatus::Quarantined->value]);
});

it('opens the collection on a failed result, with the reason, when the request has no open slot left (B93)', function (): void {
    $attempt = requestedAttemptAtPhlebotomy(['WHOLE_BLOOD']);

    // Another donor's unit reached the only open slot first, so this donation has nowhere to go.
    BloodRequestUnit::query()->update(['status' => RequestUnitStatus::ScreeningUnit->value]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSeeText('has no slots left waiting for blood')
        // A failed result, changing the target and cancelling stay open.
        ->assertActionEnabled('recordNext')
        ->assertActionEnabled('changeTarget')
        ->assertActionEnabled('cancelByDonor')
        ->mountAction('recordNext')
        ->assertActionDataSet(['result' => 'failed']);
});

it('shows a requested target summary and compatibility warning', function (): void {
    $attempt = incompatibleRequestAttempt('A', 'POSITIVE');
    $request = $attempt->request;

    // The column's state is the intent summary; the request reference staff
    // typed is its description, so the UUID is asserted as rendered text
    // rather than as column state.
    //
    // R4.1: target compatibility is a description on the blood type column, so
    // the mismatch is visible to whoever is triaging the queue without opening
    // every attempt. Asserted as a description because that is where it renders;
    // assertTableColumnStateSet reads `state`, which is the type itself.
    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnStateSet('donation_intent', 'Blood request', $attempt)
        ->assertTableColumnHasDescription('blood_type_and_rh', 'Target blocked', $attempt)
        ->assertSee((string) $request->id);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSeeText('Incompatible');
});

it('names the stage the attempt is waiting on, in the progression and on the record button', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSeeText('Waiting to be recorded')
        ->assertSeeText('Record interview')
        ->assertActionHidden('viewBloodUnit')
        ->assertSeeHtml('aria-current="step"');

    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Dr A')],
        attemptFilamentActor(),
        baseVersion: $attempt->version,
    );

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSeeText('Record physical examination');
});

it('says nothing to keep going on a visit that already ended', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'outcome_notes' => 'Donor unwell', 'collected_by' => ppl('Dr C')],
        attemptFilamentActor(),
        baseVersion: $attempt->version,
    );

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->fresh()->getKey()])
        ->assertSuccessful()
        ->assertSeeText('Donor unwell')
        ->assertActionHidden('recordNext')
        ->assertDontSeeText('Waiting to be recorded');
});

it('leads from the collected unit to the unit\'s own page', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'collected_by' => ppl('Phlebotomist'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'anticoagulant' => 'CPDA_1',
            'collection_path' => 'PROCESSING',
            'volume_ml' => 450,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
        ]);

    $unit = BloodUnit::query()->firstOrFail();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSeeHtml('href="'.ViewBloodUnit::getUrl(['record' => $unit]).'"')
        ->assertActionVisible('viewBloodUnit')
        ->assertActionHasUrl('viewBloodUnit', ViewBloodUnit::getUrl(['record' => $unit]))
        // the unit's custody history is that page's, not the visit's
        ->assertDontSeeText('Unit event history');
});
it('says nothing under the type of a requested target that fits (R4.1)', function (): void {
    $donor = T::donor(T::profile('Donor'), 'O');
    $request = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'POSITIVE');
    T::requestUnit($request);
    $attempt = walkToWaitingPhlebotomy(startTowardRequest($donor, $request));

    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnDoesNotHaveDescription('blood_type_and_rh', 'Target blocked', $attempt);
});

it('does not call a donor with no screening result and no type on record incompatible (R4.1)', function (): void {
    $donor = T::donor(T::profile('Donor'), 'O');
    $request = T::request(Filament::getTenant(), attemptFilamentActor(), 'A', 'POSITIVE');
    T::requestUnit($request);
    $attempt = startTowardRequest($donor, $request);
    $donor->update(['blood_type' => null, 'rh_factor' => null]);

    // A donor with no screening result and no type on record must not read as incompatible:
    // "not yet known" and "known to be wrong" are different states, and a
    // premature red type would send staff chasing a problem that may not exist.
    expect($attempt->blood_type)->toBeNull();

    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnDoesNotHaveDescription('blood_type_and_rh', 'Target blocked', $attempt);
});

it('judges an attempt with no screening result yet on the donor\'s type on record, as the badge shows (R4.1)', function (): void {
    $request = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'NEGATIVE');
    T::requestUnit($request, 'PACKED_RBC');
    $fits = startTowardRequest(T::donor(T::profile('Donor'), 'O', 'NEGATIVE'), $request);

    $other = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'NEGATIVE');
    T::requestUnit($other, 'PACKED_RBC');
    $doesNotFit = startTowardRequest(T::donor(T::profile('Other'), 'O', 'NEGATIVE'), $other);
    $other->update(['blood_type' => 'A', 'rh_factor' => 'POSITIVE']);

    expect($fits->blood_type)->toBeNull();

    // O- is the request's own type, so nothing is said; against an A+ request it is held.
    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnStateSet('blood_type_and_rh', 'O-', $fits)
        ->assertTableColumnDoesNotHaveDescription('blood_type_and_rh', 'Target blocked', $fits)
        ->assertTableColumnHasDescription('blood_type_and_rh', 'Target blocked', $doesNotFit);
});
it('says Target blocked in one term whatever stops the request taking the blood (R4.1, B93)', function (string $cause): void {
    $request = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'NEGATIVE');
    $slot = T::requestUnit($request, 'PACKED_RBC');
    $attempt = startTowardRequest(T::donor(T::profile('Donor'), 'O', 'NEGATIVE'), $request);

    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnDoesNotHaveDescription('blood_type_and_rh', 'Target blocked', $attempt);

    match ($cause) {
        'the request was cancelled' => $request->update(['status' => BloodRequestStatus::Cancelled]),
        'no slot is left waiting' => $slot->update(['status' => RequestUnitStatus::ScreeningUnit]),
        'the request is for another blood type' => $request->update(['blood_type' => 'A', 'rh_factor' => 'POSITIVE']),
    };

    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnHasDescription('blood_type_and_rh', 'Target blocked', $attempt);
})->with([
    'the request was cancelled',
    'no slot is left waiting',
    'the request is for another blood type',
]);

it('does not load the request per row when listing attempts', function (): void {
    $attempts = [];

    foreach (range(1, 3) as $ignored) {
        $attempts[] = incompatibleRequestAttempt('A', 'POSITIVE');
    }

    // The new column reads the request relation. DonationAttemptResource's
    // getEloquentQuery() already eager-loads it, so the real list page stays at
    // one batched query; a bare query does not and degrades to 1-then-3.
    // Asserting both is the point: it proves the eager load in the resource is
    // what protects this column, so removing it fails here.
    $count = function (array $rows): int {
        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'from `blood_requests`')) {
                $queries[] = $query;
            }
        });

        $keys = array_map(fn (DonationAttempt $a): int => $a->getKey(), $rows);

        // The path the table actually uses.
        DonationAttemptResource::getEloquentQuery()
            ->whereKey($keys)
            ->get()
            ->each(fn (DonationAttempt $a) => app(DonationTargetService::class)->compatibilityLabel($a));

        return count($queries);
    };

    $one = $count([$attempts[0]]);
    $three = $count($attempts);

    expect($one)->toBe(1)
        ->and($three)->toBe(1);
});

it('offers View event for the relevant donation section', function (DonationAction $action, string $anchor): void {
    $attempt = startAttemptInPanel();
    $event = $attempt->timeline()->create([
        'action' => $action,
        'recorded_by' => attemptFilamentActor()->getKey(),
        'occured_at' => now(),
    ]);

    Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $attempt,
        'pageClass' => ViewDonationAttempt::class,
    ])
        ->assertActionVisible(TestAction::make('viewEvent')->table($event))
        ->assertActionExists(TestAction::make('viewEvent')->table($event), fn (Action $action): bool => $action->getUrl() === $anchor)
        ->assertSeeHtml('href="'.$anchor.'"');
})->with([
    'applied' => [DonationAction::Applied, '#attempt-details'],
    'interview' => [DonationAction::PassedInterview, '#stage-interview'],
    'examination' => [DonationAction::PassedPhysicalExamination, '#stage-examination'],
    'checkup' => [DonationAction::PassedCheckup, '#stage-checkup'],
    'initial screening' => [DonationAction::PassedInitialScreening, '#stage-screening'],
    'collection' => [DonationAction::Donated, '#stage-collection'],
    'deferral' => [DonationAction::Deferred, '#donor-details'],
    'walk-in target change' => [DonationAction::ChangeToWalkIn, '#attempt-details'],
]);

it('renders permitted request links and escapes timeline notes in the native card layout', function (): void {
    $attempt = startAttemptInPanel();
    $staff = attemptFilamentActor();
    $ownRequest = T::request($this->tenant, $staff);
    $otherBank = T::facility('Private Timeline Bank');
    $otherStaff = T::staff(T::user(T::profile('Private Timeline Staff')), $otherBank);
    $privateRequest = T::request($otherBank, $otherStaff);
    $linkedEvent = $attempt->timeline()->create([
        'action' => DonationAction::ChangeToRequested,
        'recorded_by' => $staff->getKey(),
        'occured_at' => now(),
        'details' => [
            'from' => ['type' => 'REQUESTED', 'request_id' => $ownRequest->getKey()],
            'to' => ['type' => 'REQUESTED', 'request_id' => $privateRequest->getKey()],
            'reason' => '<script>alert("timeline-note")</script>',
        ],
    ]);

    Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $attempt,
        'pageClass' => ViewDonationAttempt::class,
    ])
        ->assertActionExists(TestAction::make('viewEvent')->table($linkedEvent), fn (Action $action): bool => $action->getUrl() === BloodRequestResource::getUrl('view', ['record' => $ownRequest]))
        ->assertSeeHtml('href="'.BloodRequestResource::getUrl('view', ['record' => $ownRequest]).'"')
        ->assertDontSeeHtml('href="'.BloodRequestResource::getUrl('view', ['record' => $privateRequest]).'"')
        ->assertSeeHtml('&lt;script&gt;')
        ->assertDontSeeHtml('<script>alert("timeline-note")</script>');
});

it('shows the newest timeline dates first and loads older events in batches', function (): void {
    $this->freezeTime();
    $attempt = startAttemptInPanel();

    foreach (range(1, 5) as $day) {
        $attempt->timeline()->create([
            'action' => DonationAction::ChangeToRequested,
            'recorded_by' => attemptFilamentActor()->getKey(),
            'occured_at' => now()->subDays($day),
            'details' => ['reason' => 'Event day '.$day],
        ]);
    }

    Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $attempt,
        'pageClass' => ViewDonationAttempt::class,
    ])
        ->assertSeeTextInOrder(['Event day 1', 'Event day 2', 'Event day 3', 'Event day 4'])
        ->assertDontSeeText('Event day 5')
        ->assertSeeText('Load more')
        ->set('tableRecordsPerPage', 10)
        ->assertSeeText('Event day 5')
        ->assertDontSeeText('Load more');
});

it('orders donation timeline entries by occurrence time', function (): void {
    $attempt = startAttemptInPanel();
    $staff = attemptFilamentActor();

    $attempt->timeline()->create([
        'action' => DonationAction::PassedInterview,
        'recorded_by' => $staff->getKey(),
        'occured_at' => now()->addMinute(),
    ]);
    $attempt->timeline()->create([
        'action' => DonationAction::ChangeToRequested,
        'recorded_by' => $staff->getKey(),
        'occured_at' => now(),
    ]);

    // Newest first: the shared timeline base orders by occured_at descending,
    // with id only as the same-instant tie-breaker, because staff may backdate
    // an entry to when an event actually happened.
    //
    // Asserted against the relation manager rather than the page: it mounts as
    // a nested Livewire component, so Livewire::mount() returns an island
    // placeholder and its rows never appear in the parent page's HTML.
    Livewire::test(TimelineRelationManager::class, [
        'ownerRecord' => $attempt,
        'pageClass' => ViewDonationAttempt::class,
    ])
        ->assertSuccessful()
        ->assertSeeText('History')
        ->assertSeeTextInOrder(['Passed interview', 'Changed to requested donation']);
});

it('disables starting an attempt for a donor whose attempt is in progress, and the action refuses too (R4.1)', function (): void {
    $donor = T::donor(T::profile('Donor'));
    app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: Filament::getTenant(),
        actor: attemptFilamentActor(),
    );

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertActionDisabled('startAttempt');

    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: Filament::getTenant(),
        actor: attemptFilamentActor(),
    ))->toThrow(ValidationException::class, 'not available for a donation attempt');

    expect(DonationAttempt::query()->count())->toBe(1);
});
it('denies the donations page record action to blood station staff', function (): void {
    $stationProfile = T::profile('Station');
    $stationUser = T::user($stationProfile);
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    T::staff($stationUser, $station, BsfStaffRole::Staff->value);

    Auth::guard('facility')->login($stationUser);
    Filament::setTenant($station);

    expect(DonationAttemptResource::canCreate())->toBeFalse();
});

it('hides the donation attempts resource from blood station staff', function (): void {
    $stationProfile = T::profile('Station');
    $stationUser = T::user($stationProfile);
    $station = T::facility('Ormoc Station', BsfKind::BloodStation);
    T::staff($stationUser, $station, BsfStaffRole::Staff->value);

    Auth::guard('facility')->login($stationUser);
    Filament::setTenant($station);

    expect(DonationAttemptResource::canViewAny())->toBeFalse();
});

// --- R4.1 exception: the redirect prompt and the ended-attempt filter ---

/**
 * A requested attempt at phlebotomy whose donor was typed O+ at screening,
 * against a request for the given type/rh. Pairing the two is what makes the
 * attempt "incompatible" for R4.1's redirect.
 */
function incompatibleRequestAttempt(string $requestType, string $requestRh): DonationAttempt
{
    $donor = T::donor(T::profile('Donor'), 'O');
    $request = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'POSITIVE');
    T::requestUnit($request, 'PACKED_RBC');

    $attempt = walkToWaitingPhlebotomy(startTowardRequest($donor, $request));

    // B93: stages are not recorded toward a request the donor cannot give to, so the attempt is walked while the types
    // are the same and the request is then for the given type, as when it differs from what screening found.
    $request->update(['blood_type' => $requestType, 'rh_factor' => $requestRh]);

    return $attempt->refresh();
}

it('explains on the wizard why a requested donation no longer fits, and says nothing when it does (R4.1)', function (): void {
    // The exception's premise: the donor was typed O+ but the request is A+.
    $mismatch = incompatibleRequestAttempt('A', 'POSITIVE');
    $match = incompatibleRequestAttempt('O', 'POSITIVE');

    Livewire::test(ChangeDonationTarget::class, ['record' => $mismatch->getKey()])
        ->assertSee('cannot give toward this request')
        ->assertSee('Make it a walk-in');

    // The change is still allowed here; there is only nothing to explain.
    Livewire::test(ChangeDonationTarget::class, ['record' => $match->getKey()])
        ->assertDontSee('cannot give toward this request');
});

it('opens the change target wizard for an attempt in progress', function (): void {
    $attempt = incompatibleRequestAttempt('A', 'POSITIVE');

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionVisible('changeTarget')
        ->assertActionHasUrl('changeTarget', ChangeDonationTarget::getUrl(['record' => $attempt]));
});

it('offers the redirect at every stage of an attempt in progress, and hides it once it has ended (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionVisible('changeTarget');

    $attempt->update(['status' => DonationAttemptStatus::DonorCancelled, 'ended_at' => now()]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionHidden('changeTarget');
});

it('redirects an incompatible requested donation to this blood bank\'s inventory from the wizard (R4.1)', function (): void {
    $attempt = incompatibleRequestAttempt('A', 'POSITIVE');
    $originalRequestId = $attempt->request_id;

    Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()])
        ->fillForm(['target' => 'inventory', 'details' => 'Donor typed O+, but this request needs A+.'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(DonationAttemptResource::getUrl('view', ['record' => $attempt]));

    // R4.1: the redirect is recorded with its reason, and the timeline keeps
    // both the old and the new target so the change is never unexplained.
    $event = $attempt->fresh()->timeline()->latest('id')->first();

    expect($attempt->fresh()->request_id)->toBeNull()
        ->and($attempt->fresh()->walkin_intended_bsf_id)->toBeNull()
        ->and($event->action)->toBe(DonationAction::ChangeToWalkIn)
        ->and($event->details['from']['request_id'])->toBe($originalRequestId)
        ->and($event->details['to']['type'])->toBe('WALK_IN_CURRENT_FACILITY');
});

it('requires a reason for the change (R4.1)', function (): void {
    $attempt = incompatibleRequestAttempt('A', 'POSITIVE');

    Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()])
        ->fillForm(['target' => 'inventory', 'details' => '   '])
        ->call('submit')
        ->assertHasFormErrors(['details']);

    expect($attempt->fresh()->request_id)->not->toBeNull();
});

it('lets the same kind of target be chosen again with other details, and refuses the same target (R4.1)', function (): void {
    $attempt = startAttemptInPanel();
    $first = T::facility('First Receiving Bank');
    $second = T::facility('Second Receiving Bank');
    $wizard = fn () => Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()]);

    // Inventory to a facility's stock, then to another facility's, then the same facility kept another way.
    $wizard()->fillForm(['target' => 'other_facility', 'walkin_intended_bsf_id' => $first->bsf_id, 'walkin_collection_path' => 'PROCESSING', 'walkin_blood_group' => 'ANY', 'details' => 'For the first.'])
        ->call('submit')->assertHasNoFormErrors();
    $wizard()->fillForm(['target' => 'other_facility', 'walkin_intended_bsf_id' => $second->bsf_id, 'walkin_collection_path' => 'PROCESSING', 'walkin_blood_group' => 'ANY', 'details' => 'For the second.'])
        ->call('submit')->assertHasNoFormErrors();
    $wizard()->fillForm(['target' => 'other_facility', 'walkin_intended_bsf_id' => $second->bsf_id, 'walkin_collection_path' => 'QUARANTINED', 'walkin_blood_group' => 'ANY', 'details' => 'As whole blood.'])
        ->call('submit')->assertHasNoFormErrors();

    expect($attempt->fresh())->walkin_intended_bsf_id->toBe($second->bsf_id)->walkin_collection_path->toBe('QUARANTINED');

    // Nothing about it differs: not a change.
    $versionBefore = $attempt->fresh()->version;
    $wizard()->fillForm(['target' => 'other_facility', 'walkin_intended_bsf_id' => $second->bsf_id, 'walkin_collection_path' => 'QUARANTINED', 'walkin_blood_group' => 'ANY', 'details' => 'Again.'])
        ->call('submit')->assertHasErrors(['data.target']);

    expect($attempt->fresh()->version)->toBe($versionBefore);
});

it('refuses inventory for a donation that is already for this blood bank\'s inventory, and writes nothing (R4.1)', function (): void {
    $attempt = startAttemptInPanel();
    $entries = $attempt->timeline()->count();

    Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()])
        ->fillForm(['target' => 'inventory', 'details' => 'Nothing to change.'])
        ->call('submit')
        ->assertHasErrors();

    expect($attempt->fresh()->timeline()->count())->toBe($entries);
});

it('marks the donation\'s current request in the picker, and refuses it as a new target (R4.1)', function (): void {
    $attempt = incompatibleRequestAttempt('O', 'POSITIVE');
    $other = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'POSITIVE');
    T::requestUnit($other, 'WHOLE_BLOOD');

    $page = Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()]);
    $cards = collect($page->instance()->openRequests('ours')['cards'])->keyBy('id');

    expect($cards[$attempt->request_id]['current'])->toBeTrue()
        ->and($cards[$other->getKey()]['current'])->toBeFalse();

    $page->fillForm(['target' => 'request', 'request_id' => $attempt->request_id, 'details' => 'Same request.'])
        ->call('submit')
        ->assertHasErrors();

    expect($attempt->fresh()->request_id)->toBe($attempt->request_id);
});

it('moves a donation to another request, and to a paper request that it makes (R4.1, R5.2)', function (): void {
    $attempt = incompatibleRequestAttempt('O', 'POSITIVE');
    $other = T::request(Filament::getTenant(), attemptFilamentActor(), 'O', 'POSITIVE');
    T::requestUnit($other, 'WHOLE_BLOOD');
    $outside = BloodUnitFixtures::unverifiedFacility('Outreach Station');

    Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()])
        ->fillForm(['target' => 'request', 'request_id' => $other->getKey(), 'details' => 'The other one is closer.'])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect($attempt->fresh()->request_id)->toBe($other->getKey())
        ->and($attempt->fresh()->timeline()->latest('id')->first()->action)->toBe(DonationAction::RequestChanged);

    Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()])
        ->fillForm([
            'target' => 'unverified_request',
            'paper_facility_id' => $outside->bsf_id,
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'paper_components' => ComponentChoice::DEFAULT,
            'details' => 'Their patient needs it first.',
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    $paper = BloodRequest::query()->where('from_unverified_bsf_id', $outside->getKey())->sole();

    // The donor's type was found at screening (O+), so that is the request's, and it is private to this donation.
    expect($attempt->fresh()->request_id)->toBe($paper->getKey())
        ->and($paper)->blood_type->toBe('O')->rh_factor->toBe('POSITIVE')->published_at->toBeNull()
        ->and($attempt->fresh()->timeline()->latest('id')->first()->action)->toBe(DonationAction::RequestChanged);
});

it('refuses a change made on a page the attempt has moved past, and writes nothing (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    $page = Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()]);

    DonationAttempt::query()->whereKey($attempt->getKey())->increment('version');

    $page->fillForm(['target' => 'other_facility', 'walkin_intended_bsf_id' => T::facility('Receiving Bank')->bsf_id, 'walkin_collection_path' => 'PROCESSING', 'walkin_blood_group' => 'ANY', 'details' => 'Late.'])
        ->call('submit');

    expect($attempt->fresh()->walkin_intended_bsf_id)->toBeNull();
});

it('does not open the wizard for a donation that has ended, and sends staff back to it (R4.1)', function (): void {
    $attempt = startAttemptInPanel();
    $attempt->update(['status' => DonationAttemptStatus::DonorCancelled, 'ended_at' => now()]);

    Livewire::test(ChangeDonationTarget::class, ['record' => $attempt->getKey()])
        ->assertRedirect(DonationAttemptResource::getUrl('view', ['record' => $attempt]));
});
/**
 * A finished visit whose donor is currently deferred by it — the exact state
 * the lift button exists for.
 */
function deferredDonorAttempt(?DonationAttempt $attempt = null): DonationAttempt
{
    $attempt ??= walkToWaitingPhlebotomy(startAttemptInPanel());
    $actor = attemptFilamentActor();

    $attempt->donor->update([
        'deferral_status' => DeferralSeverity::Indefinite,
        'deferral_source_attempt_id' => $attempt->getKey(),
        'deferred_until' => null,
    ]);

    $attempt->timeline()->create([
        'action' => DonationAction::Deferred,
        'details' => ['severity' => DeferralSeverity::Indefinite->value],
        'recorded_by' => $actor->getKey(),
        'occured_at' => now(),
    ]);

    $attempt->update(['status' => 'DONATED', 'ended_at' => now()]);

    return $attempt->fresh();
}

it('lifts a deferral from the attempt that set it', function (): void {
    // R4.2.4: the lift is reached from the visit whose timeline carries the
    // DEFERRED entry, because that is where the voided reason will live.
    $attempt = deferredDonorAttempt();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('liftDeferral', ['reason' => 'Re-screened, non-reactive.'])
        ->assertHasNoActionErrors();

    $donor = $attempt->donor->refresh();
    $deferred = $attempt->timeline()->where('action', DonationAction::Deferred)->sole();

    expect($donor->deferral_status)->toBeNull()
        ->and($donor->deferral_source_attempt_id)->toBeNull()
        ->and($deferred->isVoided())->toBeTrue()
        ->and($deferred->deferral_lift_reason)->toBe('Re-screened, non-reactive.')
        ->and($attempt->timeline()->where('action', DonationAction::DeferralLifted)->count())->toBe(1);
});

it('hides the lift once the deferral is gone', function (): void {
    $attempt = deferredDonorAttempt();
    $attempt->donor->update(['deferral_status' => null, 'deferral_source_attempt_id' => null]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionHidden('liftDeferral');
});

it('hides the lift on a visit that did not defer anyone', function (): void {
    // The button is scoped to `deferral_source_attempt_id`, so it cannot appear
    // on an unrelated donation by the same or another donor.
    $attempt = deferredDonorAttempt();
    $other = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $other->getKey()])
        ->assertActionHidden('liftDeferral');

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionVisible('liftDeferral');
});

it('lets an administrator of the bank that deferred a blocked donor lift the deferral, from the attempt that set it (R2.2, R4.2.4)', function (): void {
    $attempt = deferredDonorAttempt();
    $attempt->donor->profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionVisible('liftDeferral')
        ->callAction('liftDeferral', ['reason' => 'Re-screened, non-reactive.'])
        ->assertHasNoActionErrors();

    expect($attempt->donor->refresh()->deferral_status)->toBeNull();
});

it('hides the lift from a plain staff account', function (): void {
    $attempt = deferredDonorAttempt();

    // Same account, demoted to STAFF, re-authenticated so the policy reads the
    // live role rather than a session cached at login.
    $staff = attemptFilamentActor();
    $staff->update(['role' => BsfStaffRole::Staff->value]);
    Filament::auth()->user()->load('bsfStaffAccount');

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertActionHidden('liftDeferral');
});

it('requires a reason before the lift can be recorded', function (): void {
    $attempt = deferredDonorAttempt();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('liftDeferral', ['reason' => '   '])
        ->assertHasActionErrors(['reason']);

    expect($attempt->donor->refresh()->deferral_status)->toBe(DeferralSeverity::Indefinite)
        ->and($attempt->timeline()->where('action', DonationAction::Deferred)->sole()->isVoided())->toBeFalse();
});

it('shows only in-progress attempts by default', function (): void {
    $open = startAttemptInPanel();

    app(RecordDonationStageAction::class)->handle(
        $ended = startAttemptInPanel(),
        DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'outcome_notes' => 'Donor unwell', 'interviewed_by' => ppl('Dr I')],
        attemptFilamentActor(),
        baseVersion: $ended->version,
    );

    Livewire::test(ListDonationAttempts::class)
        ->assertCanSeeTableRecords([$open])
        ->assertCanNotSeeTableRecords([$ended]);
});

it('still reaches ended attempts through the tabs', function (): void {
    $open = startAttemptInPanel();

    app(RecordDonationStageAction::class)->handle(
        $ended = startAttemptInPanel(),
        DonationAction::Deferred,
        ['severity' => 'TEMPORARY', 'outcome_notes' => 'Donor unwell', 'interviewed_by' => ppl('Dr I')],
        attemptFilamentActor(),
        baseVersion: $ended->version,
    );

    // R4.1 keeps `ended_at` and the outcome notes as the permanent record of a
    // deferral, so hiding the row from the default view must never make it
    // unreachable.
    Livewire::test(ListDonationAttempts::class)
        ->set('activeTab', 'deferred')
        ->assertCanSeeTableRecords([$ended])
        ->assertCanNotSeeTableRecords([$open]);

    Livewire::test(ListDonationAttempts::class)
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$open, $ended]);
});

it('sends the old Run donation address to the attempt page', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ManageDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertRedirect(DonationAttemptResource::getUrl('view', ['record' => $attempt]));
});

// ---------------------------------------------------- a page that went stale (R4.1)

/** Someone else moves the attempt on while the page is open: a stage recorded, version bumped. */
function moveAttemptElsewhere(DonationAttempt $attempt): void
{
    app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(),
        DonationAction::PassedInterview,
        ['interviewed_by' => ppl('Recorded elsewhere')],
        attemptFilamentActor(),
        baseVersion: $attempt->fresh()->version,
    );
}

it('does not open an action on a page the attempt has moved past, and says to check the updated data', function (string $action): void {
    $attempt = startAttemptInPanel();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertDontSee('Check the updated data');

    moveAttemptElsewhere($attempt);

    $before = $attempt->fresh()->getAttributes();
    $events = $attempt->timeline()->count();

    $page->mountAction($action)
        ->assertActionNotMounted()
        ->assertSee('Check the updated data')
        // and the page now shows what is true
        ->assertSee('RECORDED ELSEWHERE');

    expect($attempt->fresh()->getAttributes())->toEqual($before);
    expect($attempt->timeline()->count())->toBe($events);
})->with(['recordNext', 'cancelByDonor', 'cancelByBank']);

it('opens an action on a page that is current, and clears the notice after its own write', function (): void {
    $attempt = startAttemptInPanel();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionMounted('recordNext');

    $page->setActionData(['interviewed_by' => ppl('Dr A')])->callMountedAction()->assertHasNoActionErrors();

    // its own write is not "somebody else's change": the next action opens
    $page->assertDontSee('Check the updated data')
        ->mountAction('recordNext')
        ->assertActionMounted('recordNext');
});

it('refuses a submit made after the attempt moved while the slide-over was open, and writes nothing', function (string $action): void {
    $attempt = startAttemptInPanel();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction($action);

    moveAttemptElsewhere($attempt);

    $page->setActionData(['interviewed_by' => ppl('Dr A'), 'examined_by' => ppl('Dr A'), 'result' => 'failed', 'severity' => 'TEMPORARY', 'amount' => 3, 'unit' => 'months', 'outcome_notes' => 'Donor unwell'])
        ->callMountedAction()
        ->assertSee('Check the updated data');

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($attempt->fresh()->outcome_notes)->toBeNull();
})->with(['recordNext', 'cancelByDonor', 'cancelByBank']);

it('does not open lift deferral on a page the attempt has moved past', function (): void {
    $attempt = deferredDonorAttempt();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()]);

    // the attempt is moved by someone else after the page showed it
    DonationAttempt::query()->whereKey($attempt->getKey())->increment('version');

    $page->mountAction('liftDeferral')
        ->assertActionNotMounted()
        ->assertSee('Check the updated data');
});

// ---------------------------------------------------- the progression queue and the donor's type (R4.1)

it('lists the stages as a vertical queue, linking only the stages that are done to their record', function (): void {
    $attempt = startAttemptInPanel();

    app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')],
        attemptFilamentActor(), baseVersion: $attempt->version,
    );

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        // the done stage links to where it is recorded, and that place exists on the page
        ->assertSeeHtml('href="#stage-interview"')
        ->assertSeeHtml('id="stage-interview"')
        ->assertSee('Waiting to be recorded')
        // none of the stages ahead of it is a link
        ->assertDontSeeHtml('href="#stage-examination"')
        ->assertDontSeeHtml('href="#stage-checkup"')
        ->assertDontSeeHtml('href="#stage-screening"')
        ->assertDontSeeHtml('href="#stage-collection"');
});

it('does not link a stage an ended attempt never reached, and says so', function (): void {
    $attempt = startAttemptInPanel();

    app(RecordDonationStageAction::class)->handle(
        $attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'Left'],
        attemptFilamentActor(), baseVersion: $attempt->version,
    );

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSuccessful()
        ->assertSee('Not reached')
        ->assertDontSeeHtml('aria-current="step"')
        ->assertDontSeeHtml('href="#stage-interview"');
});

// ---------------------------------------------------- the failed side of the record form (R4.1, R4.2.4)

/** An attempt waiting at the stage: 'interview', 'examination', 'checkup', 'screening' or 'collection'. */
function attemptWaitingAt(string $stage): DonationAttempt
{
    $attempt = startAttemptInPanel();
    $staff = attemptFilamentActor();
    $steps = [
        'interview' => [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        'examination' => [DonationAction::PassedPhysicalExamination, ['examined_by' => ppl('Dr Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5', 'pulse_rate_bpm' => 72, 'weight_kg' => '60.50']],
        'checkup' => [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        'screening' => [DonationAction::PassedInitialScreening, ['screened_by' => ppl('Nurse Screen'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'hemoglobin' => '14.5']],
    ];

    foreach ($steps as $name => [$action, $data]) {
        if ($name === $stage) {
            break;
        }

        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, $staff, baseVersion: $attempt->version);
    }

    return $attempt;
}

const FAILED_BY = ['interview' => 'interviewed_by', 'examination' => 'examined_by', 'checkup' => 'checked_up_by', 'screening' => 'screened_by', 'collection' => 'collected_by'];

it('offers a failed result at every stage, carrying who did it and the stage on the entry (R4.1)', function (string $stage): void {
    $attempt = $stage === 'collection' ? walkToWaitingPhlebotomy(startAttemptInPanel()) : attemptWaitingAt($stage);
    $column = FAILED_BY[$stage];

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [$column => ppl('Nurse Fail'), 'result' => 'failed', 'severity' => 'TEMPORARY', 'amount' => 2, 'unit' => 'weeks', 'outcome_notes' => 'Donor unwell'])
        ->assertHasNoActionErrors();

    $attempt->refresh();
    $entry = $attempt->timeline()->where('action', DonationAction::Deferred)->sole();

    expect($attempt->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($attempt->{$column})->toBe('NURSE FAIL')
        ->and($attempt->{$column.'_personnel_id'})->not->toBeNull()
        ->and($entry->details['stage'])->toBe($stage)
        ->and($attempt->donor->fresh()->deferred_until->toDateString())->toBe(now()->addWeeks(2)->toDateString());
})->with(['interview', 'examination', 'checkup', 'screening', 'collection']);

it('does not ask for the stage\'s own fields when the result is failed, nor the deferral\'s when it passed (R4.1)', function (): void {
    $attempt = attemptWaitingAt('examination');

    // Failed: no measurements, and nothing blocks the deferral.
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['examined_by' => ppl('Dr E'), 'result' => 'failed', 'severity' => 'PERMANENT', 'outcome_notes' => 'Reactive'])
        ->assertHasNoActionErrors();

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::Deferred);

    // Passed: no severity or notes.
    $attempt = attemptWaitingAt('examination');

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['examined_by' => ppl('Dr E'), 'result' => 'passed', 'blood_pressure_systolic' => 118, 'blood_pressure_diastolic' => 76, 'temperature_c' => 36.5, 'pulse_rate_bpm' => 72, 'weight_kg' => 60])
        ->assertHasNoActionErrors();

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingCheckup);
});

it('asks who did the step on a failure as on a pass (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => '', 'result' => 'failed', 'severity' => 'PERMANENT', 'outcome_notes' => 'Reactive'])
        ->assertHasActionErrors(['interviewed_by']);

    expect($attempt->fresh()->status->isOpen())->toBeTrue();
});

it('records a failure at the time staff state, counting the deferral from it (R4.1, R4.2.4)', function (): void {
    $attempt = startAttemptInPanel();
    $stated = now()->subDays(10);
    $attempt->update(['started_at' => $stated->copy()->subHour()]);
    $attempt->timeline()->update(['occured_at' => $stated->copy()->subHour()]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'interviewed_by' => ppl('Dr A'), 'result' => 'failed', 'severity' => 'TEMPORARY', 'amount' => 2, 'unit' => 'weeks', 'outcome_notes' => 'Donor unwell',
            'when' => 'earlier', 'occurred_at' => $stated->format('Y-m-d H:i'),
        ])
        ->assertHasNoActionErrors();

    $entry = $attempt->timeline()->where('action', DonationAction::Deferred)->sole();

    expect($attempt->fresh()->ended_at->format('Y-m-d H:i'))->toBe($stated->format('Y-m-d H:i'))
        ->and($entry->occured_at->format('Y-m-d H:i'))->toBe($stated->format('Y-m-d H:i'))
        ->and($entry->details['recorded_after_the_fact'])->toBeTrue()
        ->and($attempt->donor->fresh()->deferred_until->toDateString())->toBe($stated->copy()->addWeeks(2)->toDateString());
});

it('shows the stage of a failure with who did it and when (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Nurse Fail'), 'result' => 'failed', 'severity' => 'PERMANENT', 'outcome_notes' => 'Reactive'])
        ->assertSeeText('NURSE FAIL');
});

it('asks for the length of a temporary deferral and not for a lasting one', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'result' => 'failed', 'severity' => 'TEMPORARY', 'amount' => null, 'unit' => null, 'outcome_notes' => 'x'])
        ->assertHasActionErrors(['amount', 'unit']);

    expect($attempt->fresh()->status->isOpen())->toBeTrue();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'result' => 'failed', 'severity' => 'PERMANENT', 'amount' => null, 'unit' => null, 'outcome_notes' => 'Reactive'])
        ->assertHasNoActionErrors();

    expect($attempt->donor->fresh()->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($attempt->donor->fresh()->deferred_until)->toBeNull();
});

it('opens the record form on passed, with both sides in the page for the browser to show or hide', function (): void {
    $attempt = startAttemptInPanel();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['result' => 'passed', 'severity' => 'TEMPORARY']);

    // Both sides are in the page from the start: the browser shows the one chosen, so Failed needs no request.
    expect(donationAttemptMountedActionText($page))->toContain('Interviewed by')->toContain('Result')->toContain('When did this happen?')
        ->toContain('Severity')->toContain('Defer for')->toContain('Outcome notes');
});

// ---------------------------------------------------- now or earlier, and where earlier starts (R4.1)

it('asks now or earlier, and starts the time a minute after the previous event', function (): void {
    $attempt = startAttemptInPanel();

    $this->travel(30)->minutes();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['when' => 'now']);

    $html = html_entity_decode($page->getMountedActionModalHtml(), ENT_QUOTES);

    // the browser sets the time to the earliest it can be when "earlier" is chosen: one minute
    // after the APPLIED entry, which is when this attempt began
    $expected = $attempt->fresh()->started_at->copy()->startOfMinute()->addMinute()->format('Y-m-d H:i:s');

    expect($html)->toContain('Earlier')->toContain($expected);
});

it('uses the time only when earlier was chosen, and ignores one left behind after choosing now', function (): void {
    $attempt = startAttemptInPanel();

    $this->travel(30)->minutes();
    $stated = now()->subMinutes(10)->startOfMinute();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'interviewed_by' => ppl('Dr A'),
            'when' => 'now',
            'occurred_at' => $stated->format('Y-m-d H:i'),
        ])
        ->assertHasNoActionErrors();

    $entry = $attempt->fresh()->timeline()->where('action', DonationAction::PassedInterview)->firstOrFail();

    expect($entry->occured_at->equalTo($stated))->toBeFalse()
        ->and(abs($entry->occured_at->diffInSeconds(now())))->toBeLessThan(10);
});

it('requires a time when earlier is chosen', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr A'), 'when' => 'earlier', 'occurred_at' => null])
        ->assertHasActionErrors(['occurred_at']);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview);
});

it('keeps an earlier time within the preceding event and now in the browser', function (): void {
    $attempt = startAttemptInPanel();
    $this->travel(30)->minutes();
    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext');
    $document = new DOMDocument;
    @$document->loadHTML($page->getMountedActionModalHtml());
    $xpath = new DOMXPath($document);
    $field = $xpath->query('//input[@type="date"]/ancestor::*[@x-data][1]')->item(0);
    expect($field)->not->toBeNull();
    $process = new Process(['node', base_path('tests/js/date-time-fields.helper.cjs')], base_path(), ['TZ' => config('app.timezone')]);
    $process->setInput(json_encode([
        'data' => $field->getAttribute('x-data'),
        'earliest' => $attempt->started_at->copy()->startOfMinute()->format('Y-m-d H:i'),
        'now' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR));
    $process->mustRun();

    expect($process->getExitCode())->toBe(0);
});

/*
| The people who did a step (R4.1): chosen from the facility's own list or typed new, kept on
| the facility's roster, and the record keeps the name with a pointer to the person.
*/

it('adds a name typed for a step to the facility roster and points the record at that person', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('  Nurse   Lagos ')])
        ->assertHasNoActionErrors();

    $person = FacilityPersonnel::query()->where('bsf_verified_id', $this->tenant->id)->where('name', 'NURSE LAGOS')->first();

    expect($person)->not->toBeNull()
        ->and($attempt->fresh()->interviewed_by)->toBe('NURSE LAGOS')
        ->and($attempt->fresh()->interviewed_by_personnel_id)->toBe($person->id);
});

it('takes a differently spelled name as the person already on the roster', function (): void {
    $first = startAttemptInPanel();
    Livewire::test(ViewDonationAttempt::class, ['record' => $first->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Nurse Lagos')]);

    $second = startAttemptInPanel();
    Livewire::test(ViewDonationAttempt::class, ['record' => $second->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('nurse  LAGOS')]);

    expect($second->fresh()->interviewed_by_personnel_id)->toBe($first->fresh()->interviewed_by_personnel_id)
        ->and($second->fresh()->interviewed_by)->toBe('NURSE LAGOS')
        ->and(FacilityPersonnel::query()->where('name', 'NURSE LAGOS')->count())->toBe(1);
});

it('records the person who collected on the roster too', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'collected_by' => ppl('Phleb Santos'),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'anticoagulant' => 'CPDA_1',
            'collection_path' => 'PROCESSING',
            'volume_ml' => 450,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
        ])
        ->assertHasNoActionErrors();

    $person = FacilityPersonnel::query()->where('name', 'PHLEB SANTOS')->first();

    expect($attempt->fresh()->collected_by)->toBe('PHLEB SANTOS')
        ->and($attempt->fresh()->collected_by_personnel_id)->toBe($person->id);
});

it('does not record a step under a person an administrator has blocked', function (): void {
    $blocked = FacilityPersonnel::factory()->blocked()->create([
        'bsf_verified_id' => $this->tenant->id,
        'created_by' => attemptFilamentActor()->id,
        'last_name' => 'Staff',
        'first_name' => 'Former',
    ]);

    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => 'p:'.$blocked->getKey()]);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview)
        ->and($attempt->fresh()->interviewed_by)->toBeNull();
});

it('starts the field as the logged-in staff member and offers the facility list in the browser', function (): void {
    FacilityPersonnel::factory()->create([
        'bsf_verified_id' => $this->tenant->id,
        'created_by' => attemptFilamentActor()->id,
        'last_name' => 'Lagos',
        'first_name' => 'Nurse',
    ]);

    $attempt = startAttemptInPanel();

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['interviewed_by' => app(FacilityPersonnelDirectory::class)->choiceFor(attemptFilamentActor())]);

    // The list comes with the form, so nothing is requested while staff search it.
    expect($page->getMountedActionModalHtml())->toContain('NURSE LAGOS');
});

it('starts Checked up by empty, while the examination still starts on the staff member (R3.8)', function (): void {
    $attempt = startAttemptInPanel();
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr I')]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['examined_by' => app(FacilityPersonnelDirectory::class)->choiceFor(attemptFilamentActor())]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'examined_by' => ppl('Dr E'), 'blood_pressure_systolic' => 118, 'blood_pressure_diastolic' => 76,
            'temperature_c' => 36.5, 'pulse_rate_bpm' => 72, 'weight_kg' => 60,
        ]);

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(fn (array $data): bool => blank($data['checked_up_by'] ?? null));
});

it('shows what was just recorded, and the next step, as soon as a step is recorded', function (): void {
    $attempt = startAttemptInPanel();

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->assertSeeText('Record interview')
        ->assertDontSeeText('NURSE REFRESH')
        ->callAction('recordNext', ['interviewed_by' => ppl('Nurse Refresh')])
        ->assertSeeText('NURSE REFRESH')
        ->assertSeeText('Record physical examination')
        ->assertDontSeeText('Record interview');
});

it('asks for the blood pressure as two numbers and keeps the limits on the examination form (R4.1)', function (): void {
    $attempt = startAttemptInPanel();
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr I')]);

    $record = fn (array $over) => Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->callAction('recordNext', [
        'examined_by' => ppl('Dr E'), 'blood_pressure_systolic' => 118, 'blood_pressure_diastolic' => 76,
        'temperature_c' => 36.5, 'pulse_rate_bpm' => 72, 'weight_kg' => 60,
        ...$over,
    ]);

    $record(['blood_pressure_systolic' => 171])->assertHasActionErrors(['blood_pressure_systolic']);
    $record(['weight_kg' => 45])->assertHasActionErrors(['weight_kg']);
    $record(['temperature_c' => 38])->assertHasActionErrors(['temperature_c']);
    $record(['blood_pressure_diastolic' => 121])->assertHasActionErrors(['blood_pressure_diastolic']);

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination);

    $record([])->assertHasNoActionErrors();

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingCheckup)
        ->and($attempt->fresh()->blood_pressure_mmhg)->toBe('118/76');
});

it('attaches the clinical limits to each examination input (R4.1)', function (): void {
    $attempt = startAttemptInPanel();
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', ['interviewed_by' => ppl('Dr I')]);

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext');
    $html = html_entity_decode($page->getMountedActionModalHtml());

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    foreach ([
        'blood_pressure_systolic' => [90, 170],
        'blood_pressure_diastolic' => [60, 120],
        'temperature_c' => [34, 37.5],
        'pulse_rate_bpm' => [60, 100],
        'weight_kg' => [50, 500],
    ] as $field => [$minimum, $maximum]) {
        $input = $xpath->query('//input[substring(@id, string-length(@id) - string-length("'.$field.'") + 1) = "'.$field.'"]')->item(0);
        expect($input)->not->toBeNull();
        expect($input->hasAttribute('data-vital'))->toBeTrue();
        expect((float) $input->getAttribute('data-vital-min'))->toBe((float) $minimum);
        expect((float) $input->getAttribute('data-vital-max'))->toBe((float) $maximum);

        if ($field === 'blood_pressure_diastolic') {
            expect($input->getAttribute('data-vital-below'))->toBe('blood_pressure_systolic');
        }
    }

});

it('asks for the blood type at every initial screening, as one of the eight, starting on the type on record or the first when there is none, and gives hemoglobin its unit and the limits for the sex on record (R4.1, B29)', function (): void {
    $html = function (bool $donorHasType): string {
        $attempt = walkToWaitingScreening(startAttemptInPanel());
        $attempt->donor->update($donorHasType ? ['blood_type' => 'AB', 'rh_factor' => 'NEGATIVE'] : ['blood_type' => null, 'rh_factor' => null]);

        $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->mountAction('recordNext');

        return html_entity_decode($page->getMountedActionModalHtml());
    };

    $without = $html(false);

    // starts on the first option, since the dropdown has no empty one
    expect(DonationStageForms::defaults(DonationAttempt::query()->latest('id')->first()))->toHaveKey('blood_group', 'A+');

    expect($without)->toContain('Blood type')
        ->and($without)->toContain('AB-')
        ->and($without)->toContain('Hemoglobin (g/dL)')
        ->and($without)->toContain('data-vital-min="13.5"')
        ->and($without)->toContain('data-vital-max="18.5"');

    $with = $html(true);

    // A donor with a type on record is asked too, and the box starts on it.
    expect($with)->toContain('Blood type')
        ->and($with)->toContain('On the donor\'s record: AB-')
        ->and($with)->not->toContain('Rh factor')
        ->and($with)->toContain('Hemoglobin (g/dL)')
        ->and(DonationStageForms::defaults(DonationAttempt::query()->latest('id')->first()))->toHaveKey('blood_group', 'AB-');
});

/** An attempt that has passed interview, examination and checkup and waits for initial screening. */
function walkToWaitingScreening(DonationAttempt $attempt): DonationAttempt
{
    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, [
            'examined_by' => ppl('Dr Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5',
            'pulse_rate_bpm' => 72, 'weight_kg' => '60.50',
        ]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, attemptFilamentActor(), baseVersion: $attempt->version);
    }

    return $attempt;
}

it('shows the collection blood type as one locked value taken from the screening, with no empty dropdown row (R4.1)', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['blood_group' => 'O+']);

    $html = html_entity_decode($page->getMountedActionModalHtml());

    expect($html)->toContain('Blood type')
        ->and($html)->not->toContain('Rh factor')
        ->and($html)->not->toContain('Select an option');

    // nothing is sent for the blood type; the unit takes the one the screening recorded
    $page->setActionData([
        'collected_by' => ppl('Phleb'), 'anticoagulant' => 'CPDA_1', 'collection_path' => 'PROCESSING',
        'volume_ml' => 450, 'min_temp_c' => 1, 'max_temp_c' => 6,
        'expiration' => now()->addDays(35)->format('Y-m-d H:i'), 'when' => 'now',
    ])->callMountedAction();

    $unit = $attempt->fresh()->collectedBlood;

    expect($unit)->not->toBeNull()
        ->and($unit->type)->toBe('O')
        ->and($unit->rh_factor)->toBe('POSITIVE');
});

it('asks for one volume, starting at 450 mL, and keeps it as both the current and the maximum (R4.1)', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['volume_ml' => 450]);

    expect($page->html())->not->toContain('Current volume')->and($page->html())->not->toContain('Max volume');

    $page->setActionData([
        'collected_by' => ppl('Phlebotomist'), 'anticoagulant' => 'CPDA_1', 'collection_path' => 'PROCESSING',
        'volume_ml' => 420, 'min_temp_c' => 1, 'max_temp_c' => 6, 'when' => 'now',
        'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
    ])->callMountedAction();

    $unit = BloodUnit::query()->sole();

    expect($unit->max_approx_volume_ml)->toBe(420)->and($unit->current_approx_volume_ml)->toBe(420);
});

it('starts the collection temperatures at whole blood\'s storage range and holds them to it (R4.1)', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    $page = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->mountAction('recordNext')
        ->assertActionDataSet(['min_temp_c' => 1, 'max_temp_c' => 6]);

    // the browser tells staff as they leave a box
    $modal = $page->getMountedActionModalHtml();
    expect($modal)->toContain('data-vital-order-message');

    $send = fn (int $min, int $max) => $page->setActionData([
        'collected_by' => ppl('Phlebotomist'), 'anticoagulant' => 'CPDA_1', 'collection_path' => 'PROCESSING',
        'volume_ml' => 450, 'min_temp_c' => $min, 'max_temp_c' => $max, 'when' => 'now',
        'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
    ])->callMountedAction();

    $send(0, 6)->assertHasActionErrors(['min_temp_c']);
    $send(1, 7)->assertHasActionErrors(['max_temp_c']);
    expect(BloodUnit::query()->count())->toBe(0);

    $send(2, 5)->assertHasNoActionErrors();
    expect(BloodUnit::query()->sole())->min_temp_c->toBe(2)->max_temp_c->toBe(5);
});

it('lists only what was derived from the collected unit under traceability, not the collected unit again (R4.1)', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])
        ->callAction('recordNext', [
            'collected_by' => ppl('Phlebotomist'), 'anticoagulant' => 'CPDA_1', 'collection_path' => 'PROCESSING',
            'volume_ml' => 450, 'min_temp_c' => 1, 'max_temp_c' => 6,
        ])
        ->assertHasNoActionErrors();

    $whole = BloodUnit::query()->sole();
    $shown = fn (): string => Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->html();

    // nothing derived yet: the unit is shown once, as the Collected unit, and no list is offered
    $alone = $shown();
    expect($alone)->toContain($whole->serial_number)
        ->and($alone)->not->toContain('Derived from');

    $child = BloodUnit::factory()->create([
        'root_id' => $whole->root_id, 'parent_id' => $whole->serial_number, 'component' => 'PACKED_RBC',
        'derivation_type' => 'COMPONENT_PROCESSING', 'kept_by_verified_bsf' => $whole->kept_by_verified_bsf,
        'donor_id' => $whole->donor_id, 'source_bsf_id' => $whole->source_bsf_id,
    ]);

    $shownPage = Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()]);
    $with = $shownPage->html();

    // the component is listed and the whole blood unit is not repeated beside it
    expect($with)->toContain($child->serial_number)
        ->and(collect(collect($shownPage->instance()->getSchema('infolist')->getFlatComponents(withHidden: true))
            ->first(fn ($entry): bool => method_exists($entry, 'getName') && $entry->getName() === 'producedUnits')
            ->getState())->pluck('serial_number')->all())->toBe([$child->serial_number])
        ->and($with)->toContain('Derived from');
});

it('has no action buttons on the queue rows, a row opens the attempt (R4.1)', function (): void {
    $attempt = startAttemptInPanel();

    $table = Livewire::test(ListDonationAttempts::class)->assertOk()->instance()->getTable();

    expect($table->getRecordActions())->toBe([])
        ->and($table->getRecordUrl($attempt))->toBe(DonationAttemptResource::getUrl('view', ['record' => $attempt]));
});

it('shows only the blood type in its cell unless the donation is meant for a request (R4.1)', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());

    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnStateSet('blood_type_and_rh', 'O+', $attempt)
        ->assertTableColumnDoesNotHaveDescription('blood_type_and_rh', 'Not applicable', $attempt);
});

it('shows the status and the date of the last event in separate columns (R4.1)', function (): void {
    $attempt = walkToWaitingPhlebotomy(startAttemptInPanel());
    $last = $attempt->fresh()->timeline()->max('occured_at');

    $page = Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnExists('status')
        ->assertTableColumnExists('last_event')
        ->assertTableColumnDoesNotHaveDescription('status', now()->format('M j, Y'), $attempt);

    expect(Carbon\Carbon::parse($page->instance()->getTable()->getColumn('last_event')->record($attempt->fresh()->loadMax('timeline', 'occured_at'))->getState())->format('Y-m-d H:i'))
        ->toBe(Carbon\Carbon::parse($last)->format('Y-m-d H:i'));
});

it('offers the Status filter only the statuses of the tab, and only where there is a choice (R4.1)', function (): void {
    $choices = function (string $tab): array {
        $page = Livewire::test(ListDonationAttempts::class)->set('activeTab', $tab);
        $filter = collect($page->instance()->getTable()->getFilters())->first(fn ($filter): bool => $filter->getName() === 'status');

        // A filter with nothing to choose from is not among the table's filters at all.
        return $filter === null ? [] : array_keys($filter->getOptions());
    };

    expect($choices('in_progress'))->toBe(['WAITING_INTERVIEW', 'WAITING_EXAMINATION', 'WAITING_CHECKUP', 'WAITING_INITIAL_SCREENING', 'WAITING_PHLEBOTOMY'])
        ->and($choices('cancelled'))->toBe(['DONOR_CANCELLED', 'BLOOD_BANK_CANCELLED'])
        ->and($choices('donated'))->toBe([])
        ->and($choices('deferred'))->toBe([])
        ->and($choices('all'))->toHaveCount(9);
});

it('opens on In progress while All is the first tab (R4.1)', function (): void {
    $page = Livewire::test(ListDonationAttempts::class)->assertSet('activeTab', 'in_progress');

    expect(array_key_first($page->instance()->getCachedTabs()))->toBe('all');
});

it('shows the Status filter\'s choices for the tab the staff moved to, not the one they left (R4.1)', function (): void {
    $page = Livewire::test(ListDonationAttempts::class)->set('activeTab', 'deferred')->set('activeTab', 'cancelled');

    // The choices of the Status select as it is built now, from the filters form the page holds.
    $choices = fn (): array => array_keys(collect($page->instance()->getTableFiltersForm()->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => $component instanceof Select)
        ->getOptions());

    expect($choices())->toBe(['DONOR_CANCELLED', 'BLOOD_BANK_CANCELLED']);

    $page->set('activeTab', 'in_progress');

    expect($choices())->toBe(['WAITING_INTERVIEW', 'WAITING_EXAMINATION', 'WAITING_CHECKUP', 'WAITING_INITIAL_SCREENING', 'WAITING_PHLEBOTOMY']);
});

it('shows Target blocked on the list, as rendered, for a donor with no type yet (R4.1, B93)', function (): void {
    $request = T::request(Filament::getTenant(), attemptFilamentActor(), 'A', 'POSITIVE');
    T::requestUnit($request, 'PACKED_RBC');
    $donor = T::donor(T::profile('Donor'), 'O', 'NEGATIVE');
    $attempt = startTowardRequest($donor, $request);
    $donor->update(['blood_type' => null, 'rh_factor' => null]);
    $request->update(['status' => BloodRequestStatus::Cancelled]);

    Livewire::test(ListDonationAttempts::class)
        ->assertTableColumnHasDescription('blood_type_and_rh', 'Target blocked', $attempt)
        ->assertSeeText('Target blocked');
});
