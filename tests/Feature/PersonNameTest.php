<?php

use App\Models\FacilityPersonnel;
use App\Models\Profile;
use App\Services\FacilityPersonnelDirectory;
use App\Support\PersonName;
use Tests\Support\BloodUnitFixtures as T;

/*
| R1.1, R3.8, R5.1, B153 (drafted) — a person's name typed as free text is kept tidy and in capitals, whoever wrote it: a
| profile's names, a personnel or physician name. The server decides, whatever the browser did when the field was left.
*/

it('writes a name tidy and in capitals, and leaves nothing as nothing', function (): void {
    expect(PersonName::normalize('  maria   dela  cruz '))->toBe('MARIA DELA CRUZ')
        ->and(PersonName::normalize('Zoë Ñoño'))->toBe('ZOË ÑOÑO')
        ->and(PersonName::normalize(null))->toBeNull()
        ->and(PersonName::normalize('   '))->toBe('');
});

it('keeps a profile\'s last, first and middle name in capitals on every write (R1.1)', function (): void {
    $profile = Profile::factory()->create(['last_name' => 'dela  Cruz', 'first_name' => 'Maria Elena', 'middle_name' => 'santos', 'sex' => 'FEMALE', 'birthdate' => '1999-11-07']);

    expect($profile->fresh())
        ->last_name->toBe('DELA CRUZ')
        ->first_name->toBe('MARIA ELENA')
        ->middle_name->toBe('SANTOS');

    $profile->update(['first_name' => 'ana']);

    expect($profile->fresh()->first_name)->toBe('ANA');
});

it('keeps a personnel name in capitals, in four parts, and finds it again in any case (R3.8)', function (): void {
    T::seedReferenceData();
    $bank = T::facility('Roster Bank');
    $staff = T::staff(T::user(T::profile('Reyes', 'Ana')), $bank);
    $directory = app(FacilityPersonnelDirectory::class);

    $person = $directory->add($bank->id, ['last_name' => 'mendoza', 'first_name' => 'carlo', 'middle_name' => 'dela   rosa'], $staff);
    $again = $directory->add($bank->id, ['last_name' => 'MENDOZA', 'first_name' => 'Carlo', 'middle_name' => 'Dela Rosa'], $staff);

    expect($person->name)->toBe('CARLO DELA ROSA MENDOZA')
        ->and($again->getKey())->toBe($person->getKey())
        ->and(FacilityPersonnel::query()->where('bsf_verified_id', $bank->id)->where('name', 'CARLO DELA ROSA MENDOZA')->count())->toBe(1);
});

it('splits a name written as one line into its parts, and shows and compares the four parts the same way everywhere (R1.1, R3.8)', function (): void {
    expect(PersonName::fromLine('carlo  dela rosa  Mendoza'))->toBe(['last_name' => 'MENDOZA', 'first_name' => 'CARLO', 'middle_name' => 'DELA ROSA', 'suffix' => null])
        ->and(PersonName::fromLine('Mendoza'))->toBe(['last_name' => 'MENDOZA', 'first_name' => null, 'middle_name' => null, 'suffix' => null])
        ->and(PersonName::display('Mendoza', 'Carlo', 'Dela Rosa', 'jr.'))->toBe('CARLO DELA ROSA MENDOZA II')
        ->and(PersonName::key('Mendoza', 'Carlo', null, null))->toBe(PersonName::key(' MENDOZA ', 'carlo'))
        ->and(PersonName::key('Mendoza', 'Carlo', null, 'Jr.'))->not->toBe(PersonName::key('Mendoza', 'Carlo'));
});
