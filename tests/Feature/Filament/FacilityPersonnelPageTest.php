<?php

use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfStaffRole;
use App\Enums\PersonnelKind;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Filament\Facility\Resources\FacilityPersonnel\Pages\ListFacilityPersonnel;
use App\Filament\Facility\Resources\Physicians\Pages\ListPhysicians;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Services\FacilityPersonnelDirectory;
use App\Services\FacilityPersonnelRoster;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| The administrator's pages for the facility's two lists, Physicians and Other Personnel (R3.8, B166): correct a name, move a person to
| the other list, merge a duplicate, block or unblock a person, tie one to an account. Only an administrator of the facility sees
| them, and each change leaves an audit entry.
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

function rosterPerson(string $line, bool $blocked = false, bool $physician = false): FacilityPersonnel
{
    $factory = FacilityPersonnel::factory()->named($line);

    return ($blocked ? $factory->blocked() : $factory)
        ->when($physician, fn ($factory) => $factory->physician())
        ->create(['bsf_verified_id' => test()->tenant->id, 'created_by' => test()->admin->id]);
}

/** An attempt that names the person as the one who interviewed. */
function attemptNaming(FacilityPersonnel $person, string $column = 'interviewed_by'): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Named'.uniqid())),
        bloodBank: test()->tenant,
        actor: test()->admin,
    );

    $attempt->forceFill([$column => $person->name, "{$column}_personnel_id" => $person->id])->save();

    return $attempt;
}

/**
 * The Records count of each person on the page as filtered, by name. The count is added by the Records period filter,
 * so it is read from the rows the page lists, not from a record looked up on its own.
 *
 * @return array<string, int>
 */
function recordCounts(Testable $page): array
{
    return $page->instance()->getTableRecords()->mapWithKeys(fn (FacilityPersonnel $person): array => [$person->name => (int) $person->records_count])->all();
}

/** The four name parts the Edit window asks for, with the list the person is on. */
function editData(array $parts, string $kind = 'OTHER'): array
{
    return ['last_name' => null, 'first_name' => null, 'middle_name' => null, 'suffix' => null, ...$parts, 'kind' => $kind];
}

it('lists the facility personnel to an administrator, with how many steps name each', function (): void {
    $lagos = rosterPerson('Nurse Lagos');
    attemptNaming($lagos);
    attemptNaming($lagos, 'screened_by');
    $other = rosterPerson('Phleb Santos');

    Livewire::test(ListFacilityPersonnel::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$lagos, $other]);

    expect(recordCounts(Livewire::test(ListFacilityPersonnel::class)))->toBe(['NURSE LAGOS' => 2, 'PHLEB SANTOS' => 0]);
});

it('keeps physicians and other personnel on their own lists, each facility its own, and shows blocked ones only when asked (R3.8, R5.1)', function (): void {
    $nurse = rosterPerson('Nurse Lagos');
    $doctor = rosterPerson('Dr Ana Reyes', physician: true);
    $gone = rosterPerson('Former Staff', blocked: true);

    $otherBank = T::facility('Other Bank');
    $otherAdmin = T::staff(T::user(T::profile('Other')), $otherBank, BsfStaffRole::Administrator->value);
    $theirs = FacilityPersonnel::factory()->create(['bsf_verified_id' => $otherBank->id, 'created_by' => $otherAdmin->id]);

    Livewire::test(ListFacilityPersonnel::class)
        ->assertCanSeeTableRecords([$nurse])
        ->assertCanNotSeeTableRecords([$doctor, $gone, $theirs])
        ->filterTable('status', 'blocked')
        ->assertCanSeeTableRecords([$gone])
        ->assertCanNotSeeTableRecords([$nurse, $doctor, $theirs]);

    Livewire::test(ListPhysicians::class)
        ->assertCanSeeTableRecords([$doctor])
        ->assertCanNotSeeTableRecords([$nurse, $gone, $theirs]);
});

it('is not available to staff who are not administrators', function (): void {
    $staffUser = T::user(T::profile('Plain'));
    T::staff($staffUser, $this->tenant, BsfStaffRole::Staff->value);
    Auth::guard('facility')->login($staffUser);

    expect(FacilityPersonnelResource::canViewAny())->toBeFalse();

    Livewire::test(ListFacilityPersonnel::class)->assertForbidden();
    Livewire::test(ListPhysicians::class)->assertForbidden();
});

it('corrects a person\'s name on the list and on every record that names them, and audits it (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagoss');
    $attempt = attemptNaming($person);

    Livewire::test(ListFacilityPersonnel::class)
        ->callTableAction('edit', $person, editData(['last_name' => 'Lagos', 'first_name' => 'Nurse', 'middle_name' => 'dela  Cruz', 'suffix' => 'jr.']))
        ->assertHasNoTableActionErrors();

    expect($person->fresh()->name)->toBe('NURSE DELA CRUZ LAGOS II')
        ->and($attempt->fresh()->interviewed_by)->toBe('NURSE DELA CRUZ LAGOS II')
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PERSONNEL_RENAMED'))->count())->toBe(1);
});

it('refuses a suffix that is not a generational one, and a correction that would give two people the same name, and points to merging (R3.8)', function (): void {
    rosterPerson('Nurse Lagos');
    $typo = rosterPerson('Nurse Lagoss');
    $roster = app(FacilityPersonnelRoster::class);

    expect(fn () => $roster->update($typo, ['last_name' => 'Lagos', 'first_name' => 'Nurse'], PersonnelKind::Other, $this->admin))
        ->toThrow(ValidationException::class, 'Merge the two')
        ->and(fn () => $roster->update($typo, ['last_name' => 'Lagos', 'first_name' => 'Nurse', 'suffix' => 'MD'], PersonnelKind::Other, $this->admin))
        ->toThrow(ValidationException::class, 'generational');

    expect($typo->fresh()->name)->toBe('NURSE LAGOSS');
});

it('moves a person to the other list, keeping their records, and audits it (R3.8, R5.1)', function (): void {
    $person = rosterPerson('Dr Ana Reyes');
    $attempt = attemptNaming($person);

    Livewire::test(ListFacilityPersonnel::class)
        ->callTableAction('edit', $person, editData(['last_name' => 'Reyes', 'first_name' => 'Dr Ana'], 'PHYSICIAN'))
        ->assertHasNoTableActionErrors();

    expect($person->fresh()->isPhysician())->toBeTrue()
        ->and($attempt->fresh()->interviewed_by_personnel_id)->toBe($person->id)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PERSONNEL_KIND_CHANGED'))->count())->toBe(1);
});

it('merges a duplicate into the person it is: records follow, the duplicate is deleted (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagos');
    $duplicate = rosterPerson('N. Lagos');
    $viaDuplicate = attemptNaming($duplicate);
    $viaPerson = attemptNaming($person, 'checked_up_by');

    Livewire::test(ListFacilityPersonnel::class)
        ->callTableAction('merge', $duplicate, ['into' => $person->id])
        ->assertHasNoTableActionErrors();

    expect(FacilityPersonnel::query()->whereKey($duplicate->id)->exists())->toBeFalse()
        ->and($viaDuplicate->fresh()->interviewed_by_personnel_id)->toBe($person->id)
        ->and($viaDuplicate->fresh()->interviewed_by)->toBe('NURSE LAGOS')
        ->and($viaPerson->fresh()->checked_up_by_personnel_id)->toBe($person->id)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PERSONNEL_MERGED'))->count())->toBe(1);
});

it('does not merge a person into themselves, a blocked person, a person on the other list, or an account holder into a duplicate (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagos');
    $blocked = rosterPerson('Old Hand', blocked: true);
    $doctor = rosterPerson('Dr Ana Reyes', physician: true);
    $linked = rosterPerson('Account Holder');
    $linked->update(['bsf_staff_account_id' => $this->admin->id]);
    $roster = app(FacilityPersonnelRoster::class);

    expect(fn () => $roster->merge($person, $person, $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => $roster->merge($person, $blocked, $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => $roster->merge($person, $doctor, $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => $roster->merge($linked, $person, $this->admin))->toThrow(ValidationException::class);
});

it('blocks a person from use but keeps their records, and unblocks them again (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagos');
    $attempt = attemptNaming($person);
    $directory = app(FacilityPersonnelDirectory::class);

    Livewire::test(ListFacilityPersonnel::class)
        ->callTableAction('block', $person)
        ->assertHasNoTableActionErrors();

    expect($person->fresh()->isBlocked())->toBeTrue()
        ->and($attempt->fresh()->interviewed_by_personnel_id)->toBe($person->id)
        ->and($directory->options($this->tenant->id))->not->toHaveKey('p:'.$person->id);

    expect(fn () => $directory->resolve($this->tenant->id, 'p:'.$person->id, $this->admin, 'interviewed_by'))
        ->toThrow(ValidationException::class);

    Livewire::test(ListFacilityPersonnel::class)
        ->filterTable('status', 'blocked')
        ->callTableAction('unblock', $person)
        ->assertHasNoTableActionErrors();

    expect($person->fresh()->isBlocked())->toBeFalse()
        ->and($directory->options($this->tenant->id))->toHaveKey('p:'.$person->id);
});

it('ties a person to the staff account that is them, under the account name (R3.8)', function (): void {
    $colleague = T::staff(T::user(T::profile('Tan', 'Gus')), $this->tenant, BsfStaffRole::Staff->value);
    $person = rosterPerson('G. Tan');
    $attempt = attemptNaming($person);

    Livewire::test(ListFacilityPersonnel::class)
        ->callTableAction('link', $person, ['account' => $colleague->id])
        ->assertHasNoTableActionErrors();

    expect($person->fresh()->bsf_staff_account_id)->toBe($colleague->id)
        ->and($person->fresh()->name)->toBe('GUS TAN')
        ->and($attempt->fresh()->interviewed_by)->toBe('GUS TAN');
});

it('lets only an active administrator of the same facility change the list (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagos');
    $roster = app(FacilityPersonnelRoster::class);

    $plain = T::staff(T::user(T::profile('Plain', 'Pat')), $this->tenant, BsfStaffRole::Staff->value);
    $otherBank = T::facility('Other Bank');
    $foreign = T::staff(T::user(T::profile('Foreign', 'Fay')), $otherBank, BsfStaffRole::Administrator->value);

    $suspended = T::staff(T::user(T::profile('Susp', 'Sam')), $this->tenant, BsfStaffRole::Administrator->value);
    $suspended->update(['suspended' => true]);

    foreach ([$plain, $foreign, $suspended] as $actor) {
        expect(fn () => $roster->block($person, BsfStaffAccount::query()->find($actor->id)))
            ->toThrow(AuthorizationException::class);
    }

    expect($person->fresh()->isBlocked())->toBeFalse();
});

it('lets an administrator add a physician or a person from the page, by their name parts (R3.8, R5.1)', function (): void {
    Livewire::test(ListFacilityPersonnel::class)
        ->callAction('add', ['last_name' => '  cruz ', 'first_name' => 'Aide', 'middle_name' => null, 'suffix' => 'III'])
        ->assertHasNoActionErrors();

    Livewire::test(ListPhysicians::class)
        ->callAction('add', ['last_name' => 'Reyes', 'first_name' => 'Ana', 'middle_name' => null, 'suffix' => null])
        ->assertHasNoActionErrors();

    $aide = FacilityPersonnel::query()->where('bsf_verified_id', $this->tenant->id)->where('name', 'AIDE CRUZ III')->sole();
    $ana = FacilityPersonnel::query()->where('bsf_verified_id', $this->tenant->id)->where('name', 'ANA REYES')->sole();

    expect($aide->kind)->toBe(PersonnelKind::Other)
        ->and($ana->kind)->toBe(PersonnelKind::Physician);
});

it('does not overwrite an entry another administrator changed while the window was open (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagoss');

    $page = Livewire::test(ListFacilityPersonnel::class)
        ->mountTableAction('edit', $person)
        ->setTableActionData([...editData(['last_name' => 'Lagos', 'first_name' => 'Nurse']), 'version' => $person->fresh()->version]);

    // Someone else corrects the same entry before this one is submitted.
    app(FacilityPersonnelRoster::class)->update($person, ['last_name' => 'Lagoz', 'first_name' => 'Nurse'], PersonnelKind::Other, $this->admin);

    $page->callMountedTableAction()->assertNotified('Changed by someone else');

    expect($person->fresh()->name)->toBe('NURSE LAGOZ');
});

it('refuses a change made against an older version of the entry (R3.8)', function (): void {
    $person = rosterPerson('Nurse Lagos');
    $seen = $person->fresh()->version;
    $roster = app(FacilityPersonnelRoster::class);
    $roster->update($person, ['last_name' => 'Lagos', 'first_name' => 'Nurse', 'middle_name' => 'L.'], PersonnelKind::Other, $this->admin, $seen);

    expect($person->fresh()->version)->toBe($seen + 1)
        ->and(fn () => $roster->block($person, $this->admin, $seen))->toThrow(ValidationException::class, 'changed by someone else');
});

it('lists people without an account by default, and account holders when asked', function (): void {
    $plain = rosterPerson('Nurse Lagos');
    $holder = rosterPerson('Account Holder');
    $holder->update(['bsf_staff_account_id' => $this->admin->id]);

    Livewire::test(ListFacilityPersonnel::class)
        ->assertCanSeeTableRecords([$plain])
        ->assertCanNotSeeTableRecords([$holder])
        ->filterTable('account', 'has')
        ->assertCanSeeTableRecords([$holder])
        ->assertCanNotSeeTableRecords([$plain]);
});

it('disables every way to change a person with an account but the list, with a reason; that is done through the account (B92)', function (): void {
    $holder = rosterPerson('Account Holder');
    $holder->update(['bsf_staff_account_id' => $this->admin->id]);

    Livewire::test(ListFacilityPersonnel::class)
        ->filterTable('account', 'has')
        ->assertTableActionDisabledWithReason('block', $holder)
        ->assertTableActionDisabledWithReason('link', $holder)
        ->assertTableActionDisabledWithReason('merge', $holder);

    expect(fn () => app(FacilityPersonnelRoster::class)->block($holder, $this->admin))
        ->toThrow(ValidationException::class, 'Users');

    expect($holder->fresh()->isBlocked())->toBeFalse();
});

it('does not tie a person to an account whose profile is blocked (R3.8)', function (): void {
    $blockedUser = T::user(T::profile('Vega', 'Dan'));
    $blocked = T::staff($blockedUser, $this->tenant, BsfStaffRole::Staff->value);
    $blockedUser->profile->update(['block_status' => ProfileBlockStatus::Blocked]);
    $person = rosterPerson('D. Vega');

    expect(fn () => app(FacilityPersonnelRoster::class)->linkToAccount($person, $blocked, $this->admin))
        ->toThrow(ValidationException::class, 'not blocked');

    expect($person->fresh()->bsf_staff_account_id)->toBeNull();
});

it('carries a correction and a merge to the requests a physician is the physician of, counts them, and leaves the request dates alone (R3.8, R5.1)', function (): void {
    $person = rosterPerson('Dr. Ana Reyes', physician: true);
    $duplicate = rosterPerson('Dr. A. Reyes', physician: true);
    $request = T::request($this->tenant, $this->admin);
    $request->forceFill(['physician' => $duplicate->name, 'physician_personnel_id' => $duplicate->id])->saveQuietly();
    $stamp = $request->fresh()->updated_at;

    expect(FacilityPersonnel::query()->withRecordCount()->find($duplicate->id)->records_count)->toBe(1);

    Livewire::test(ListPhysicians::class)
        ->callTableAction('edit', $duplicate, editData(['last_name' => 'Reyes', 'first_name' => 'Dr. Anna'], 'PHYSICIAN'))
        ->assertHasNoTableActionErrors();

    expect($request->fresh()->physician)->toBe('DR. ANNA REYES');

    Livewire::test(ListPhysicians::class)
        ->callTableAction('merge', $duplicate, ['into' => $person->id])
        ->assertHasNoTableActionErrors();

    $after = $request->fresh();

    expect($after->physician)->toBe('DR. ANA REYES')
        ->and($after->physician_personnel_id)->toBe($person->id)
        ->and($after->updated_at->equalTo($stamp))->toBeTrue()
        ->and(FacilityPersonnel::query()->withRecordCount()->find($person->id)->records_count)->toBe(1);
});

it('counts the records of the last 30 days by default, and of the last 7 days or all time when asked, keeping everyone listed (R3.8)', function (): void {
    $worker = rosterPerson('Nurse Lagos');
    $idle = rosterPerson('Phleb Santos');

    // An attempt is dated by when it started, a request by when it was made.
    attemptNaming($worker)->forceFill(['started_at' => now()->subDays(2)])->save();
    attemptNaming($worker, 'screened_by')->forceFill(['started_at' => now()->subDays(20)])->save();
    attemptNaming($worker)->forceFill(['started_at' => now()->subDays(45)])->save();
    $request = T::request($this->tenant, $this->admin, published: true);
    $request->forceFill(['physician_personnel_id' => $worker->id, 'requested_at' => now()->subDays(40)])->save();

    $page = Livewire::test(ListFacilityPersonnel::class)->assertCanSeeTableRecords([$worker, $idle]);

    expect(recordCounts($page))->toBe(['NURSE LAGOS' => 2, 'PHLEB SANTOS' => 0]);

    $page->filterTable('period', '7')->assertCanSeeTableRecords([$worker, $idle]);
    expect(recordCounts($page))->toBe(['NURSE LAGOS' => 1, 'PHLEB SANTOS' => 0]);

    $page->filterTable('period', 'all');
    expect(recordCounts($page))->toBe(['NURSE LAGOS' => 4, 'PHLEB SANTOS' => 0]);

    $page->filterTable('period', '30');
    expect(recordCounts($page))->toBe(['NURSE LAGOS' => 2, 'PHLEB SANTOS' => 0]);
});

it('counts a record of exactly the period\'s edge in, and the one before it out (R3.8)', function (): void {
    $this->travelTo(now()->startOfSecond());
    $person = rosterPerson('Nurse Lagos');

    attemptNaming($person)->forceFill(['started_at' => now()->subDays(7)])->save();
    attemptNaming($person)->forceFill(['started_at' => now()->subDays(7)->subSecond()])->save();

    expect(FacilityPersonnel::query()->withRecordCount(now()->subDays(7))->find($person->id)->records_count)->toBe(1)
        ->and(FacilityPersonnel::query()->withRecordCount()->find($person->id)->records_count)->toBe(2);
});

it('sorts the people by their Records in the chosen period (R3.8)', function (): void {
    $few = rosterPerson('Nurse Few');
    $many = rosterPerson('Nurse Many');
    attemptNaming($few);
    attemptNaming($many);
    attemptNaming($many, 'screened_by');
    attemptNaming($many, 'collected_by')->forceFill(['started_at' => now()->subDays(60)])->save();

    $page = Livewire::test(ListFacilityPersonnel::class)->sortTable('records_count', 'desc');
    expect($page->instance()->getTableRecords()->pluck('name')->all())->toBe(['NURSE MANY', 'NURSE FEW']);

    $page->sortTable('records_count', 'asc');
    expect($page->instance()->getTableRecords()->pluck('name')->all())->toBe(['NURSE FEW', 'NURSE MANY']);
});
