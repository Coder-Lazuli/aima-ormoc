<?php

use App\Models\Patient;
use App\Services\PatientDirectory;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| The patients a facility can name on its own blood requests (R5.6, B166): searched on the server, added with the four name parts, the
| sex and the birthdate, and accepted only from the facility's own list. Nothing here depends on a form.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Roster Bank');
    $this->staff = T::staff(T::user(T::profile('Reyes', 'Ana')), $this->bank);
    $this->directory = app(PatientDirectory::class);
});

function newPatient(object $test, array $facts = []): Patient
{
    return $test->directory->add($test->bank->id, [
        'last_name' => 'Cruz', 'first_name' => 'Eli', 'middle_name' => null, 'suffix' => null, 'sex' => 'MALE', 'birthdate' => '1990-05-04', ...$facts,
    ], $test->staff);
}

it('adds a patient from the four name parts, the sex and the birthdate, tidied, under the facility (R5.6)', function (): void {
    $patient = newPatient($this, ['last_name' => '  cruz ', 'first_name' => 'eli', 'middle_name' => 'dela   rosa', 'suffix' => 'jr.', 'sex' => 'male', 'birthdate' => '2001-03-09']);

    expect($patient->name)->toBe('ELI DELA ROSA CRUZ II')
        ->and($patient->suffix)->toBe('II')
        ->and($patient->sex)->toBe('MALE')
        ->and($patient->birthdate->toDateString())->toBe('2001-03-09')
        ->and($patient->bsf_verified_id)->toBe($this->bank->id)
        ->and($patient->created_by)->toBe($this->staff->id);
});

it('takes the same six facts, however spaced or capitalized, as one patient, and any difference as another (R5.6)', function (): void {
    $first = newPatient($this);

    expect(newPatient($this, ['last_name' => 'CRUZ', 'first_name' => ' eli '])->id)->toBe($first->id)
        ->and(newPatient($this, ['birthdate' => '1990-05-05'])->id)->not->toBe($first->id)
        ->and(newPatient($this, ['sex' => 'FEMALE'])->id)->not->toBe($first->id)
        ->and(newPatient($this, ['middle_name' => 'Ramos'])->id)->not->toBe($first->id)
        ->and(newPatient($this, ['suffix' => 'III'])->id)->not->toBe($first->id)
        ->and(Patient::query()->count())->toBe(5);
});

it('keeps the same patient at two facilities as two patients (R5.6, R7.4)', function (): void {
    $other = T::facility('Other Bank');
    $otherStaff = T::staff(T::user(T::profile('Uy', 'Gil')), $other);
    $mine = newPatient($this);
    $theirs = $this->directory->add($other->id, ['last_name' => 'Cruz', 'first_name' => 'Eli', 'sex' => 'MALE', 'birthdate' => '1990-05-04'], $otherStaff);

    expect($mine->id)->not->toBe($theirs->id);
});

it('refuses a patient with a name, sex, birthdate or suffix that is missing or wrong, and a birthdate in the future (R5.6)', function (array $facts): void {
    expect(fn () => newPatient($this, $facts))->toThrow(ValidationException::class);

    expect(Patient::query()->count())->toBe(0);
})->with([
    'no last name' => [['last_name' => '']],
    'no first name' => [['first_name' => '  ']],
    'no sex' => [['sex' => '']],
    'a sex that is neither' => [['sex' => 'OTHER']],
    'no birthdate' => [['birthdate' => '']],
    'a birthdate that is not a date' => [['birthdate' => 'last spring']],
    'a birthdate in the future' => [['birthdate' => '2999-01-01']],
    'a professional suffix' => [['suffix' => 'MD']],
]);

it('takes a newborn: a patient has no age limit (R5.6)', function (): void {
    expect(newPatient($this, ['birthdate' => now()->toDateString()])->birthdate->toDateString())->toBe(now()->toDateString());
});

it('searches by the words typed, in any order, among the facility\'s active patients only, and offers nothing for a blank search (R5.6, R7.4)', function (): void {
    $maria = newPatient($this, ['last_name' => 'Santos', 'first_name' => 'Maria', 'middle_name' => 'Dela Cruz']);
    $juan = newPatient($this, ['last_name' => 'Reyes', 'first_name' => 'Juan']);
    $blocked = newPatient($this, ['last_name' => 'Santos', 'first_name' => 'Pedro']);
    $blocked->update(['blocked_at' => now()]);

    $other = T::facility('Other Bank');
    $otherStaff = T::staff(T::user(T::profile('Uy', 'Gil')), $other);
    $this->directory->add($other->id, ['last_name' => 'Santos', 'first_name' => 'Maria', 'sex' => 'FEMALE', 'birthdate' => '1980-01-01'], $otherStaff);

    expect(array_keys($this->directory->search($this->bank->id, 'santos')))->toBe([$maria->id])
        ->and(array_keys($this->directory->search($this->bank->id, 'cruz maria')))->toBe([$maria->id])
        ->and(array_keys($this->directory->search($this->bank->id, 'juan')))->toBe([$juan->id])
        ->and($this->directory->search($this->bank->id, '   '))->toBe([])
        ->and($this->directory->search($this->bank->id, 'nobody'))->toBe([]);

    // Each label tells two people of one name apart.
    expect($this->directory->search($this->bank->id, 'santos maria')[(string) $maria->id])->toBe('MARIA DELA CRUZ SANTOS · M · 4 May 1990');
});

it('accepts only a patient of the facility\'s own list that is not blocked, or the facts of a new one (R5.6, R7.4)', function (): void {
    $other = T::facility('Other Bank');
    $otherStaff = T::staff(T::user(T::profile('Uy', 'Gil')), $other);
    $theirs = $this->directory->add($other->id, ['last_name' => 'Out', 'first_name' => 'Sider', 'sex' => 'MALE', 'birthdate' => '1970-01-01'], $otherStaff);
    $mine = newPatient($this);
    $blocked = newPatient($this, ['first_name' => 'Pedro']);
    $blocked->update(['blocked_at' => now()]);

    expect($this->directory->resolve($this->bank->id, (string) $mine->id, $this->staff)->id)->toBe($mine->id)
        ->and($this->directory->resolve($this->bank->id, $mine->id, $this->staff)->id)->toBe($mine->id)
        ->and(fn () => $this->directory->resolve($this->bank->id, (string) $theirs->id, $this->staff, 'patient'))->toThrow(ValidationException::class)
        ->and(fn () => $this->directory->resolve($this->bank->id, (string) $blocked->id, $this->staff, 'patient'))->toThrow(ValidationException::class, 'blocked')
        ->and(fn () => $this->directory->resolve($this->bank->id, 'Maria Santos', $this->staff, 'patient'))->toThrow(ValidationException::class)
        ->and(fn () => $this->directory->resolve($this->bank->id, '', $this->staff, 'patient'))->toThrow(ValidationException::class)
        ->and($this->directory->resolve($this->bank->id, ['last_name' => 'New', 'first_name' => 'Patient', 'sex' => 'FEMALE', 'birthdate' => '2010-02-02'], $this->staff)->name)->toBe('PATIENT NEW');
});

it('will not add a blocked patient back (R5.6)', function (): void {
    $patient = newPatient($this);
    $patient->update(['blocked_at' => now()]);

    expect(fn () => newPatient($this))->toThrow(ValidationException::class, 'blocked')
        ->and(Patient::query()->count())->toBe(1);
});

it('cannot hold two entries for the same six facts at a facility (R5.6)', function (): void {
    newPatient($this);

    expect(fn () => Patient::query()->create([
        'bsf_verified_id' => $this->bank->id, 'last_name' => 'Cruz', 'first_name' => 'Eli', 'sex' => 'MALE', 'birthdate' => '1990-05-04', 'created_by' => $this->staff->id,
    ]))->toThrow(QueryException::class);
});
