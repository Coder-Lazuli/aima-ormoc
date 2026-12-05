<?php

use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodUnitTimeline;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.2 — the two print buttons on the unit page. The label rules are in R82UnitLabelTest.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

it('offers both labels on a screened unit (R8.2)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionEnabled('printFullLabel')
        ->assertActionEnabled('printMinimalLabel');
});

it('shows the full label disabled but the minimal label open on a unit still being processed (R8.2)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Processing);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionDisabled('printFullLabel')
        ->assertActionEnabled('printMinimalLabel');
});

it('records nothing when a label is printed, however often (R8.2)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff);
    $timeline = BloodUnitTimeline::query()->count();

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('printFullLabel')
        ->callAction('printFullLabel')
        ->callAction('printMinimalLabel')
        ->assertHasNoActionErrors();

    expect($unit->fresh()->version)->toBe($unit->version)
        ->and(BloodUnitTimeline::query()->count())->toBe($timeline);
});

it('lets only the facility holding the unit print either label (R8.2)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff);
    $other = T::staff(T::user(T::profile('Other', 'Clerk')), T::facility('Maasin Blood Bank'), 'ADMINISTRATOR');

    expect($this->staffUser->can('printLabel', $unit))->toBeTrue()
        ->and($other->user->can('printLabel', $unit))->toBeFalse();
});
