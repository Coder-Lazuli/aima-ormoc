<?php

use App\Enums\PersonnelKind;
use App\Filament\Facility\Resources\BloodRequests\Pages\CreateBloodRequest;
use App\Models\FacilityPersonnel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.8, R5.1, B166 — the picker staff use to name a physician or the person who did a step: chosen from the facility's own list, or added
| there in a window with the four name parts. Any staff member may add; the lists themselves are an administrator's to manage.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Plain', 'Staff'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

it('lets any staff member add a physician from the request form, and chooses them (R3.8, R5.1)', function (): void {
    $page = Livewire::test(CreateBloodRequest::class)
        ->callAction(
            TestAction::make('createOption')->schemaComponent('physician'),
            data: ['last_name' => 'reyes', 'first_name' => 'ana', 'middle_name' => null, 'suffix' => 'jr.'],
        )
        ->assertHasNoFormErrors();

    $person = FacilityPersonnel::query()->forFacility($this->bank->id)->sole();

    expect($person->kind)->toBe(PersonnelKind::Physician)
        ->and($person->name)->toBe('ANA REYES II')
        ->and($person->created_by)->toBe($this->staff->id);

    $page->assertSchemaStateSet(['physician' => 'p:'.$person->id]);
});

it('refuses a suffix that is not a generational one when a person is added in the window (R3.8)', function (): void {
    Livewire::test(CreateBloodRequest::class)
        ->callAction(
            TestAction::make('createOption')->schemaComponent('physician'),
            data: ['last_name' => 'Reyes', 'first_name' => 'Ana', 'middle_name' => null, 'suffix' => 'MD'],
        )
        ->assertHasActionErrors(['suffix']);

    expect(FacilityPersonnel::query()->count())->toBe(0);
});
