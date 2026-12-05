<?php

use App\Enums\PersonnelKind;
use App\Enums\ProfileBlockStatus;
use App\Models\FacilityPersonnel;
use App\Services\FacilityPersonnelDirectory;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| The people a facility can name (R3.8, R5.1, B166): its accounts and the two lists of those with none, read together; and how a
| choice, or the four name parts of a new person, becomes one of them. Nothing here depends on a form.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Roster Bank');
    $this->staff = T::staff(T::user(T::profile('Reyes', 'Ana')), $this->bank);
    $this->directory = app(FacilityPersonnelDirectory::class);
});

function directoryPerson(object $test, string $line, array $state = []): FacilityPersonnel
{
    return FacilityPersonnel::factory()->named($line)->create(['bsf_verified_id' => $test->bank->id, 'created_by' => $test->staff->id, ...$state]);
}

it('offers the facility accounts and the people on its lists together, once each, alphabetically (R3.8)', function (): void {
    $carlo = directoryPerson($this, 'Carlo Mendoza');
    $doctor = directoryPerson($this, 'Dr Ben Cruz', ['kind' => PersonnelKind::Physician->value]);

    expect($this->directory->options($this->bank->id))
        ->toBe(['a:'.$this->staff->id => 'ANA REYES', 'p:'.$carlo->id => 'CARLO MENDOZA', 'p:'.$doctor->id => 'DR BEN CRUZ']);
});

it('offers only the physicians for a physician, and never an account that is not marked as one (R5.1)', function (): void {
    directoryPerson($this, 'Carlo Mendoza');
    $doctor = directoryPerson($this, 'Dr Ben Cruz', ['kind' => PersonnelKind::Physician->value]);

    expect($this->directory->options($this->bank->id, PersonnelKind::Physician))->toBe(['p:'.$doctor->id => 'DR BEN CRUZ']);
});

it('offers nobody from another facility (R3.8, R7.4)', function (): void {
    $other = T::facility('Other Bank');
    T::staff(T::user(T::profile('Santos', 'Ben')), $other);

    expect(array_values($this->directory->options($this->bank->id)))->toBe(['ANA REYES']);
});

it('still offers and accepts a staff member whose account is only suspended (R3.8)', function (): void {
    // Suspension limits access to the system; it is not a withdrawal of consent.
    $suspended = T::staff(T::user(T::profile('Lim', 'Cora')), $this->bank);
    $suspended->update(['suspended' => true]);

    expect(array_values($this->directory->options($this->bank->id)))->toBe(['ANA REYES', 'CORA LIM']);

    $person = $this->directory->resolve($this->bank->id, 'a:'.$suspended->id, $this->staff);

    expect($person->bsf_staff_account_id)->toBe($suspended->id)
        ->and($person->name)->toBe('CORA LIM');
});

it('neither offers nor accepts a staff member whose profile is blocked, with or without an entry (R3.8)', function (): void {
    $blockedUser = T::user(T::profile('Vega', 'Dan'));
    $blocked = T::staff($blockedUser, $this->bank);
    $entry = $this->directory->resolve($this->bank->id, 'a:'.$blocked->id, $this->staff);

    $blockedUser->profile->update(['block_status' => ProfileBlockStatus::Blocked]);

    expect(array_values($this->directory->options($this->bank->id)))->toBe(['ANA REYES'])
        ->and(fn () => $this->directory->resolve($this->bank->id, 'p:'.$entry->id, $this->staff, 'interviewed_by'))->toThrow(ValidationException::class, 'blocked');

    // No entry yet: choosing the account, or adding the name, must not mint one around the block.
    $otherUser = T::user(T::profile('Ito', 'Eli'));
    $other = T::staff($otherUser, $this->bank);
    $otherUser->profile->update(['block_status' => ProfileBlockStatus::Blocked]);

    expect(fn () => $this->directory->resolve($this->bank->id, 'a:'.$other->id, $this->staff, 'interviewed_by'))->toThrow(ValidationException::class, 'blocked')
        ->and(fn () => $this->directory->add($this->bank->id, ['last_name' => 'Ito', 'first_name' => 'Eli'], $this->staff))->toThrow(ValidationException::class, 'blocked')
        ->and(FacilityPersonnel::query()->where('name', 'ELI ITO')->exists())->toBeFalse()
        ->and($entry->fresh()->isProfileBlocked())->toBeTrue()
        ->and($blocked->fresh()->suspended)->toBeFalse();
});

it('does not offer a blocked person (R3.8)', function (): void {
    directoryPerson($this, 'Dina Cruz', ['blocked_at' => now()]);

    expect(array_values($this->directory->options($this->bank->id)))->toBe(['ANA REYES']);
});

it('adds a new person from the four name parts, tidied, under the facility, on the list asked for (R3.8)', function (): void {
    $person = $this->directory->add($this->bank->id, ['last_name' => '  cruz ', 'first_name' => 'eli', 'middle_name' => 'dela   rosa', 'suffix' => 'jr.'], $this->staff);

    expect($person->name)->toBe('ELI DELA ROSA CRUZ II')
        ->and($person->last_name)->toBe('CRUZ')
        ->and($person->suffix)->toBe('II')
        ->and($person->kind)->toBe(PersonnelKind::Other)
        ->and($person->bsf_verified_id)->toBe($this->bank->id)
        ->and($person->created_by)->toBe($this->staff->id)
        ->and($person->bsf_staff_account_id)->toBeNull();

    expect($this->directory->add($this->bank->id, ['last_name' => 'Reyes', 'first_name' => 'Ana Lou'], $this->staff, PersonnelKind::Physician)->kind)->toBe(PersonnelKind::Physician);
});

it('treats different spacing and capitals as the same person, and a different middle name or suffix as another (R3.8)', function (): void {
    $first = $this->directory->add($this->bank->id, ['last_name' => 'Cruz', 'first_name' => 'Eli', 'middle_name' => 'dela Rosa'], $this->staff);
    $again = $this->directory->add($this->bank->id, ['last_name' => 'CRUZ', 'first_name' => 'ELI', 'middle_name' => 'Dela   rosa'], $this->staff);
    $junior = $this->directory->add($this->bank->id, ['last_name' => 'Cruz', 'first_name' => 'Eli', 'middle_name' => 'dela Rosa', 'suffix' => 'Jr.'], $this->staff);
    $other = $this->directory->add($this->bank->id, ['last_name' => 'Cruz', 'first_name' => 'Eli'], $this->staff);

    expect($again->id)->toBe($first->id)
        ->and($junior->id)->not->toBe($first->id)
        ->and($other->id)->not->toBe($first->id)
        ->and(FacilityPersonnel::query()->count())->toBe(3);
});

it('keeps the same name at two facilities as two people (R3.8)', function (): void {
    $other = T::facility('Other Bank');
    $otherStaff = T::staff(T::user(T::profile('Uy', 'Gil')), $other);

    $a = $this->directory->add($this->bank->id, ['last_name' => 'Cruz', 'first_name' => 'Eli'], $this->staff);
    $b = $this->directory->add($other->id, ['last_name' => 'Cruz', 'first_name' => 'Eli'], $otherStaff);

    expect($a->id)->not->toBe($b->id);
});

it('links a name that is an account at the facility to that account (R3.8)', function (): void {
    $person = $this->directory->add($this->bank->id, ['last_name' => 'reyes', 'first_name' => 'ana'], $this->staff);

    expect($person->bsf_staff_account_id)->toBe($this->staff->id)
        ->and($person->name)->toBe('ANA REYES');

    // The account is the same person whichever way the name is written afterwards.
    expect($this->directory->add($this->bank->id, ['last_name' => 'Reyes', 'first_name' => 'Ana'], $this->staff)->id)->toBe($person->id)
        ->and($this->directory->resolve($this->bank->id, 'a:'.$this->staff->id, $this->staff)->id)->toBe($person->id);
});

it('links an existing entry to an account added later with that name (R3.8)', function (): void {
    $person = $this->directory->add($this->bank->id, ['last_name' => 'Tan', 'first_name' => 'Gus'], $this->staff);
    $account = T::staff(T::user(T::profile('Tan', 'Gus')), $this->bank);

    $again = $this->directory->add($this->bank->id, ['last_name' => 'Tan', 'first_name' => 'Gus'], $this->staff);

    expect($again->id)->toBe($person->id)
        ->and($again->fresh()->bsf_staff_account_id)->toBe($account->id)
        ->and(FacilityPersonnel::query()->count())->toBe(1);
});

it('refuses a person an administrator has blocked instead of adding them back (R3.8)', function (): void {
    directoryPerson($this, 'Hal Ocampo', ['blocked_at' => now()]);

    expect(fn () => $this->directory->add($this->bank->id, ['last_name' => 'Ocampo', 'first_name' => 'Hal'], $this->staff, field: 'interviewed_by'))
        ->toThrow(ValidationException::class);

    expect(FacilityPersonnel::query()->count())->toBe(1);
});

it('refuses a new person with no last or first name, or a suffix that is not generational (R3.8)', function (array $parts): void {
    expect(fn () => $this->directory->add($this->bank->id, $parts, $this->staff, field: 'interviewed_by'))->toThrow(ValidationException::class);
})->with([
    'no names' => [['last_name' => "  \t ", 'first_name' => '']],
    'no first name' => [['last_name' => 'Cruz', 'first_name' => '']],
    'no last name' => [['last_name' => '', 'first_name' => 'Eli']],
    'a professional suffix' => [['last_name' => 'Cruz', 'first_name' => 'Eli', 'suffix' => 'MD']],
]);

it('accepts only a person on the facility list, of the list asked for (R3.8, R5.1)', function (): void {
    $other = T::facility('Other Bank');
    $strangerStaff = T::staff(T::user(T::profile('Uy', 'Gil')), $other);
    $stranger = FacilityPersonnel::factory()->named('Out Sider')->create(['bsf_verified_id' => $other->id, 'created_by' => $strangerStaff->id]);
    $nurse = directoryPerson($this, 'Nurse Lagos');
    $doctor = directoryPerson($this, 'Dr Ana Cruz', ['kind' => PersonnelKind::Physician->value]);

    expect(fn () => $this->directory->resolve($this->bank->id, 'p:'.$stranger->id, $this->staff, 'interviewed_by'))->toThrow(ValidationException::class)
        ->and(fn () => $this->directory->resolve($this->bank->id, 'nobody', $this->staff, 'interviewed_by'))->toThrow(ValidationException::class)
        ->and(fn () => $this->directory->resolve($this->bank->id, '', $this->staff, 'physician', PersonnelKind::Physician))->toThrow(ValidationException::class)
        ->and(fn () => $this->directory->resolve($this->bank->id, 'p:'.$nurse->id, $this->staff, 'physician', PersonnelKind::Physician))->toThrow(ValidationException::class)
        ->and($this->directory->resolve($this->bank->id, 'p:'.$doctor->id, $this->staff, 'physician', PersonnelKind::Physician)->id)->toBe($doctor->id)
        // A physician may do a step as anyone may.
        ->and($this->directory->resolve($this->bank->id, $doctor->id, $this->staff, 'interviewed_by')->id)->toBe($doctor->id);
});

it('will not add a person to the physicians who is already on the other list (R5.1)', function (): void {
    directoryPerson($this, 'Nurse Lagos');

    expect(fn () => $this->directory->add($this->bank->id, ['last_name' => 'Lagos', 'first_name' => 'Nurse'], $this->staff, PersonnelKind::Physician, 'physician'))
        ->toThrow(ValidationException::class, 'Other Personnel');
});

it('cannot hold two entries for one name at a facility (R3.8)', function (): void {
    directoryPerson($this, 'Ivy Go');

    expect(fn () => directoryPerson($this, 'IVY  go'))->toThrow(QueryException::class);
});
