<?php

use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\BloodRequests\Pages\CreateBloodRequest;
use App\Filament\Facility\Resources\Patients\Pages\ListPatients;
use App\Filament\Facility\Resources\Patients\Pages\ViewPatient;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Facility\Resources\Patients\RelationManagers\PatientRequestsRelationManager;
use App\Models\Audit;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Services\PatientDirectory;
use App\Services\PatientRoster;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| The administrator's page for the facility's list of patients (R5.6, B166): correct a patient, merge a duplicate, block or unblock a
| patient. Only an administrator of the facility sees it, each change leaves an audit entry that names no one, and the picker on the
| request form lets any staff member add a patient.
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

function listedPatient(string $line, string $sex = 'MALE', string $birthdate = '1990-05-04', ?object $facility = null, ?object $by = null): Patient
{
    return app(PatientDirectory::class)->fromLine(($facility ?? test()->tenant)->id, $line, $by ?? test()->admin, $sex, $birthdate);
}

/** A request of the facility for the patient, as a request made from the list would be. */
function patientRequest(Patient $patient): BloodRequest
{
    $request = T::request($patient->facility, test()->admin);
    $request->forceFill(['patient_id' => $patient->id, 'patient_name' => $patient->name])->saveQuietly();

    return $request->fresh();
}

it('lists the facility\'s own patients to an administrator, with how many requests name each, and blocked ones only when asked (R5.6, R7.4)', function (): void {
    $mine = listedPatient('Maria Santos');
    $gone = listedPatient('Pedro Reyes');
    $gone->update(['blocked_at' => now()]);
    patientRequest($mine);
    patientRequest($mine);

    $otherBank = T::facility('Other Bank');
    $otherAdmin = T::staff(T::user(T::profile('Other')), $otherBank, BsfStaffRole::Administrator->value);
    $theirs = listedPatient('Their Patient', facility: $otherBank, by: $otherAdmin);

    $page = Livewire::test(ListPatients::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$gone, $theirs]);

    expect($page->instance()->getTableRecords()->first()->requests_count)->toBe(2);

    Livewire::test(ListPatients::class)
        ->filterTable('status', 'blocked')
        ->assertCanSeeTableRecords([$gone])
        ->assertCanNotSeeTableRecords([$mine, $theirs]);
});

it('is not available to staff who are not administrators (R5.6)', function (): void {
    $staffUser = T::user(T::profile('Plain'));
    T::staff($staffUser, $this->tenant, BsfStaffRole::Staff->value);
    Auth::guard('facility')->login($staffUser);

    expect(PatientResource::canViewAny())->toBeFalse();

    Livewire::test(ListPatients::class)->assertForbidden();
});

it('corrects a patient on the list and on every request that names them, and audits it without naming anyone (R5.6, R2.7)', function (): void {
    $patient = listedPatient('Maria Santoss');
    $request = patientRequest($patient);
    $stamp = $request->updated_at;

    Livewire::test(ListPatients::class)
        ->callTableAction('edit', $patient, ['last_name' => 'Santos', 'first_name' => 'Maria', 'middle_name' => null, 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1991-06-07'])
        ->assertHasNoTableActionErrors();

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PATIENT_UPDATED'))->sole();

    expect($patient->fresh()->name)->toBe('MARIA SANTOS')
        ->and($patient->fresh()->sex)->toBe('FEMALE')
        ->and($request->fresh()->patient_name)->toBe('MARIA SANTOS')
        ->and($request->fresh()->updated_at->equalTo($stamp))->toBeTrue()
        ->and($audit->details['fields'])->toBe(['last_name', 'sex', 'birthdate'])
        ->and(json_encode([$audit->description, $audit->details]))->not->toContain('SANTOS')->not->toContain('1991');
});

it('refuses a correction that would make two entries the same patient, and points to merging (R5.6)', function (): void {
    listedPatient('Maria Santos');
    $typo = listedPatient('Maria Santoss');

    expect(fn () => app(PatientRoster::class)->update($typo, ['last_name' => 'Santos', 'first_name' => 'Maria', 'sex' => 'MALE', 'birthdate' => '1990-05-04'], $this->admin))
        ->toThrow(ValidationException::class, 'Merge the two');

    expect($typo->fresh()->name)->toBe('MARIA SANTOSS');
});

it('merges a duplicate into the patient it is: requests follow, the duplicate is deleted, and different facts need a confirmation (R5.6)', function (): void {
    $patient = listedPatient('Maria Santos');
    $duplicate = listedPatient('Maria Santoss');
    $viaDuplicate = patientRequest($duplicate);
    $roster = app(PatientRoster::class);

    // Another sex or birthdate says they may be two people: staff confirm they are not.
    $other = listedPatient('Maria Santos', 'FEMALE', '1985-01-01');
    expect(fn () => $roster->merge($other, $patient, $this->admin))->toThrow(ValidationException::class, 'Confirm');

    Livewire::test(ListPatients::class)
        ->callTableAction('merge', $duplicate, ['into' => $patient->id, 'confirm_differences' => false])
        ->assertHasNoTableActionErrors();

    expect(Patient::query()->whereKey($duplicate->id)->exists())->toBeFalse()
        ->and($viaDuplicate->fresh()->patient_id)->toBe($patient->id)
        ->and($viaDuplicate->fresh()->patient_name)->toBe('MARIA SANTOS')
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PATIENT_MERGED'))->count())->toBe(1);

    $roster->merge($other, $patient, $this->admin, confirmDifferences: true);

    expect(Patient::query()->whereKey($other->id)->exists())->toBeFalse();
});

it('does not merge a patient into themselves or into a blocked patient (R5.6)', function (): void {
    $patient = listedPatient('Maria Santos');
    $blocked = listedPatient('Pedro Reyes');
    $blocked->update(['blocked_at' => now()]);
    $roster = app(PatientRoster::class);

    expect(fn () => $roster->merge($patient, $patient, $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => $roster->merge($patient, $blocked, $this->admin, confirmDifferences: true))->toThrow(ValidationException::class);
});

it('blocks a patient from new requests but keeps their requests, and unblocks them again (R5.6)', function (): void {
    $patient = listedPatient('Maria Santos');
    $request = patientRequest($patient);
    $directory = app(PatientDirectory::class);

    Livewire::test(ListPatients::class)
        ->callTableAction('block', $patient)
        ->assertHasNoTableActionErrors();

    expect($patient->fresh()->isBlocked())->toBeTrue()
        ->and($request->fresh()->patient_id)->toBe($patient->id)
        ->and($directory->search($this->tenant->id, 'santos'))->toBe([])
        ->and(fn () => $directory->resolve($this->tenant->id, $patient->id, $this->admin))->toThrow(ValidationException::class);

    Livewire::test(ListPatients::class)
        ->filterTable('status', 'blocked')
        ->callTableAction('unblock', $patient)
        ->assertHasNoTableActionErrors();

    expect($patient->fresh()->isBlocked())->toBeFalse()
        ->and(array_keys($directory->search($this->tenant->id, 'santos')))->toBe([$patient->id]);
});

it('lets only an active administrator of the same facility change the list (R5.6)', function (): void {
    $patient = listedPatient('Maria Santos');
    $roster = app(PatientRoster::class);

    $plain = T::staff(T::user(T::profile('Plain', 'Pat')), $this->tenant, BsfStaffRole::Staff->value);
    $otherBank = T::facility('Other Bank');
    $foreign = T::staff(T::user(T::profile('Foreign', 'Fay')), $otherBank, BsfStaffRole::Administrator->value);
    $suspended = T::staff(T::user(T::profile('Susp', 'Sam')), $this->tenant, BsfStaffRole::Administrator->value);
    $suspended->update(['suspended' => true]);

    foreach ([$plain, $foreign, $suspended] as $actor) {
        expect(fn () => $roster->block($patient, BsfStaffAccount::query()->find($actor->id)))->toThrow(AuthorizationException::class);
    }

    expect($patient->fresh()->isBlocked())->toBeFalse();
});

it('does not overwrite an entry another administrator changed while the window was open (R5.6)', function (): void {
    $patient = listedPatient('Maria Santoss');
    $roster = app(PatientRoster::class);
    $facts = ['last_name' => 'Santos', 'first_name' => 'Maria', 'middle_name' => null, 'suffix' => null, 'sex' => 'MALE', 'birthdate' => '1990-05-04'];

    $page = Livewire::test(ListPatients::class)
        ->mountTableAction('edit', $patient)
        ->setTableActionData([...$facts, 'version' => $patient->fresh()->version]);

    $roster->update($patient, [...$facts, 'last_name' => 'Santoz'], $this->admin);

    $page->callMountedTableAction()->assertNotified('Changed by someone else');

    expect($patient->fresh()->name)->toBe('MARIA SANTOZ')
        ->and(fn () => $roster->block($patient, $this->admin, $patient->fresh()->version - 1))->toThrow(ValidationException::class, 'changed by someone else');
});

it('lets an administrator add a patient from the page (R5.6)', function (): void {
    Livewire::test(ListPatients::class)
        ->callAction('add', ['last_name' => '  cruz ', 'first_name' => 'Aide', 'middle_name' => null, 'suffix' => 'III', 'sex' => 'FEMALE', 'birthdate' => '2012-12-12'])
        ->assertHasNoActionErrors();

    expect(Patient::query()->where('bsf_verified_id', $this->tenant->id)->where('name', 'AIDE CRUZ III')->exists())->toBeTrue();
});

it('shows the requests that name a patient on the patient\'s page, and keeps it to the facility\'s administrators (R5.6)', function (): void {
    $patient = listedPatient('Maria Santos');
    $request = patientRequest($patient);
    $elsewhere = patientRequest(listedPatient('Pedro Reyes'));

    Livewire::test(PatientRequestsRelationManager::class, ['ownerRecord' => $patient, 'pageClass' => ViewPatient::class])
        ->assertCanSeeTableRecords([$request])
        ->assertCanNotSeeTableRecords([$elsewhere]);

    Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertSuccessful();

    $plain = T::user(T::profile('Plain'));
    T::staff($plain, $this->tenant, BsfStaffRole::Staff->value);
    Auth::guard('facility')->login($plain);

    Livewire::test(ViewPatient::class, ['record' => $patient->getKey()])->assertForbidden();
});

it('lets any staff member add a patient from the request form, and chooses them (R5.6)', function (): void {
    $staffUser = T::user(T::profile('Plain', 'Staff'));
    $staff = T::staff($staffUser, $this->tenant, BsfStaffRole::Staff->value);
    $this->actingAs($staffUser, 'facility');

    $page = Livewire::test(CreateBloodRequest::class)
        ->callAction(
            TestAction::make('createOption')->schemaComponent('patient'),
            data: ['last_name' => 'santos', 'first_name' => 'maria', 'middle_name' => null, 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1999-11-07'],
        )
        ->assertHasNoFormErrors();

    $patient = Patient::query()->forFacility($this->tenant->id)->sole();

    expect($patient->name)->toBe('MARIA SANTOS')
        ->and($patient->created_by)->toBe($staff->id);

    $page->assertSchemaStateSet(['patient' => (string) $patient->id]);
});
