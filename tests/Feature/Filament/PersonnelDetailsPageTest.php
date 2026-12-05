<?php

use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfStaffRole;
use App\Enums\DonationAction;
use App\Enums\PersonnelKind;
use App\Enums\RequestUnitAction;
use App\Filament\Facility\Resources\DomainLogs\Pages\ListDomainLogs;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Filament\Facility\Resources\FacilityPersonnel\Pages\ViewFacilityPersonnel;
use App\Filament\Facility\Resources\Physicians\Pages\ViewPhysician;
use App\Filament\Facility\Resources\Physicians\RelationManagers\PhysicianRequestsRelationManager;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Services\FacilityPersonnelRoster;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R3.8, R7.5 — a listed person's own page, and the facility's domain log narrowed to what they did. The logs hold no
| name, so a person is found through the records that name them: the entry of each step they did, and the "Request made"
| entries of the requests they are the physician of.
*/

beforeEach(function (): void {
    $this->user = T::user(T::profile('Admin'));
    $this->tenant = T::facility('Roster Blood Bank');
    $this->admin = T::staff($this->user, $this->tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($this->user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

function listedPerson(string $name, ?object $facility = null, ?object $creator = null): FacilityPersonnel
{
    return FacilityPersonnel::factory()->named($name)->create([
        'bsf_verified_id' => ($facility ?? test()->tenant)->id,
        'created_by' => ($creator ?? test()->admin)->id,
    ]);
}

/** An attempt with one step recorded in its log, the person named in the step's field. */
function attemptWithStep(string $column, ?FacilityPersonnel $person, DonationAction $action): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Named'.uniqid())),
        bloodBank: test()->tenant,
        actor: test()->admin,
    );

    if ($person !== null) {
        $attempt->forceFill([$column => $person->name, "{$column}_personnel_id" => $person->id])->save();
    }

    $attempt->timeline()->create(['action' => $action, 'recorded_by' => test()->admin->id, 'occured_at' => now()]);

    return $attempt;
}

/** The facility's domain log as it reads for the person: the action of each row, by attempt or request. */
function logFor(?FacilityPersonnel $person, mixed $id = null): Testable
{
    return Livewire::test(ListDomainLogs::class)
        ->set('tableFilters.personnel.person', $person?->id ?? $id);
}

/** @return list<string> */
function actionsOf(Testable $page): array
{
    return $page->instance()->getTableRecords()->pluck('action')->sort()->values()->all();
}

it('maps every step of a donation to the one entry that records it', function (): void {
    expect(array_keys(DonationAttempt::PERSONNEL_STEP_ACTIONS))->toBe(DonationAttempt::PERSONNEL_COLUMNS)
        ->and(collect(DonationAttempt::PERSONNEL_STEP_ACTIONS)->every(fn (string $action): bool => DonationAction::tryFrom($action) !== null))->toBeTrue();
});

it('shows a person the entry of the step they did, and no other entry of the attempt (R3.8, R7.5)', function (string $column, string $action): void {
    $person = listedPerson('Nurse Lagos');
    $attempt = attemptWithStep($column, $person, DonationAction::from($action));
    // Entries of the same attempt that are not this step: the attempt's own start is already in its log.
    $attempt->timeline()->create(['action' => DonationAction::Deferred, 'recorded_by' => $this->admin->id, 'occured_at' => now()]);

    expect(actionsOf(logFor($person)))->toBe([$action]);
})->with(fn (): array => collect(DonationAttempt::PERSONNEL_STEP_ACTIONS)->map(fn (string $action, string $column): array => [$column, $action])->all());

it('leaves out another person\'s step, and the same person\'s step on another field', function (): void {
    $lagos = listedPerson('Nurse Lagos');
    $santos = listedPerson('Phleb Santos');

    // Lagos interviewed, Santos examined the same attempt: each has only their own entry.
    $attempt = attemptWithStep('interviewed_by', $lagos, DonationAction::PassedInterview);
    $attempt->forceFill(['examined_by' => $santos->name, 'examined_by_personnel_id' => $santos->id])->save();
    $attempt->timeline()->create(['action' => DonationAction::PassedPhysicalExamination, 'recorded_by' => $this->admin->id, 'occured_at' => now()]);

    expect(actionsOf(logFor($lagos)))->toBe(['PASSED_INTERVIEW'])
        ->and(actionsOf(logFor($santos)))->toBe(['PASSED_PHYSICAL_EXAMINATION']);
});

it('shows the physician the "Request made" entries of the requests they ordered (R5.1, R3.8)', function (): void {
    $physician = listedPerson('Dr Reyes');
    $other = listedPerson('Dr Cruz');

    $mine = T::request($this->tenant, $this->admin, published: true);
    $mine->forceFill(['physician_personnel_id' => $physician->id])->save();
    $theirs = T::request($this->tenant, $this->admin, published: true);
    $theirs->forceFill(['physician_personnel_id' => $other->id])->save();

    foreach ([$mine, $mine, $theirs] as $request) {
        $slot = $request->units()->create(['component' => 'WHOLE_BLOOD', 'status' => 'PENDING', 'handling_bsf_verified_id' => null, 'created_at' => now(), 'updated_at' => now(), 'version' => 1]);
        $slot->timeline()->create(['action' => RequestUnitAction::RequestMade, 'recorded_by' => $this->admin->id, 'occured_at' => now(), 'description' => 'Requested.']);
    }

    // One entry for each slot of their own request, and none of another physician's.
    expect(actionsOf(logFor($physician)))->toBe(['REQUEST_MADE', 'REQUEST_MADE'])
        ->and(actionsOf(logFor($other)))->toBe(['REQUEST_MADE']);
});

it('carries a person\'s entries to the person they are merged into, and follows a rename (R3.8)', function (): void {
    $person = listedPerson('Nurse Lagos');
    $duplicate = listedPerson('N. Lagos');
    attemptWithStep('interviewed_by', $duplicate, DonationAction::PassedInterview);
    attemptWithStep('checked_up_by', $person, DonationAction::PassedCheckup);

    expect(actionsOf(logFor($duplicate)))->toBe(['PASSED_INTERVIEW']);

    app(FacilityPersonnelRoster::class)->merge($duplicate, $person, $this->admin, (int) $duplicate->fresh()->version);
    app(FacilityPersonnelRoster::class)->update($person->fresh(), ['last_name' => 'Lagos-Reyes', 'first_name' => 'Nurse'], PersonnelKind::Other, $this->admin, (int) $person->fresh()->version);

    expect(actionsOf(logFor($person)))->toBe(['PASSED_CHECKUP', 'PASSED_INTERVIEW'])
        ->and(actionsOf(logFor(null, $duplicate->id)))->toBe([]);
});

it('shows nothing for another facility\'s person or one that does not exist, rather than the whole log', function (): void {
    $otherBank = T::facility('Other Blood Bank');
    $otherAdmin = T::staff(T::user(T::profile('Other')), $otherBank, BsfStaffRole::Administrator->value);
    $theirs = listedPerson('Their Nurse', $otherBank, $otherAdmin);

    attemptWithStep('interviewed_by', listedPerson('Nurse Lagos'), DonationAction::PassedInterview);

    expect(actionsOf(logFor($theirs)))->toBe([])
        ->and(actionsOf(logFor(null, 999999)))->toBe([])
        ->and(actionsOf(Livewire::test(ListDomainLogs::class)))->not->toBe([]);
});

it('edits from the page and shows the new name, and a merge carries on at the person it was merged into (R3.8)', function (): void {
    $person = listedPerson('Nurse Lagos');
    $duplicate = listedPerson('N. Lagos');

    Livewire::test(ViewFacilityPersonnel::class, ['record' => $person->getKey()])
        ->callAction('edit', ['last_name' => 'Lagos-Reyes', 'first_name' => 'Nurse', 'middle_name' => null, 'suffix' => null, 'kind' => 'OTHER'])
        ->assertHasNoActionErrors();

    expect($person->fresh()->name)->toBe('NURSE LAGOS-REYES');

    Livewire::test(ViewFacilityPersonnel::class, ['record' => $duplicate->getKey()])
        ->callAction('merge', ['into' => $person->id])
        ->assertHasNoActionErrors()
        ->assertRedirect(FacilityPersonnelResource::pageOf($person));

    expect(FacilityPersonnel::query()->whereKey($duplicate->id)->exists())->toBeFalse();
});

it('keeps a person\'s page and log to the facility\'s own administrators (R3.8, R7.5)', function (): void {
    $person = listedPerson('Nurse Lagos');

    $plain = T::user(T::profile('Plain'));
    T::staff($plain, $this->tenant, BsfStaffRole::Staff->value);
    Auth::guard('facility')->login($plain);

    Livewire::test(ViewFacilityPersonnel::class, ['record' => $person->getKey()])->assertForbidden();

    // Another facility's administrator is shown nothing of this facility's person.
    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::user(T::profile('Outsider'));
    T::staff($outsider, $otherBank, BsfStaffRole::Administrator->value);
    Auth::guard('facility')->login($outsider);
    Filament::setTenant($otherBank);

    expect(actionsOf(logFor($person)))->toBe([]);
});

it('lists on a physician\'s page the requests that name them as the physician, and no one else\'s (R3.8, R5.1, B166)', function (): void {
    $doctor = FacilityPersonnel::factory()->named('Dr Ana Reyes')->physician()->create(['bsf_verified_id' => $this->tenant->id, 'created_by' => $this->admin->id]);
    $other = FacilityPersonnel::factory()->named('Dr Ben Cruz')->physician()->create(['bsf_verified_id' => $this->tenant->id, 'created_by' => $this->admin->id]);
    $ordered = T::request($this->tenant, $this->admin);
    $ordered->forceFill(['physician_personnel_id' => $doctor->id, 'physician' => $doctor->name])->saveQuietly();
    $notOrdered = T::request($this->tenant, $this->admin);
    $notOrdered->forceFill(['physician_personnel_id' => $other->id, 'physician' => $other->name])->saveQuietly();

    Livewire::test(PhysicianRequestsRelationManager::class, ['ownerRecord' => $doctor, 'pageClass' => ViewPhysician::class])
        ->assertCanSeeTableRecords([$ordered])
        ->assertCanNotSeeTableRecords([$notOrdered]);

    Livewire::test(ViewPhysician::class, ['record' => $doctor->getKey()])->assertSuccessful();
});
