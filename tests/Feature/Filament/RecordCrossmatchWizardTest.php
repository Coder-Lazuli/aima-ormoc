<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\RecordCrossmatch;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.5 — a crossmatch is recorded from a wizard opened on a unit's page: the patient, then the result. The rules
| of which patient can be chosen are CrossmatchPatientFinderTest's; here the wizard is wired to them.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);

    $this->unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $this->request = T::request($this->bank, $this->staff);
    $this->slot = T::requestUnit($this->request);
});

it('opens from the unit page for a stored unit this facility holds, and for no other (R4.2.5)', function (string $case, bool $opens): void {
    $unit = match ($case) {
        'stored' => $this->unit,
        'not yet stored' => T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined),
        'past its expiration' => T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]),
        'held elsewhere' => T::unit(
            $other = T::facility('Maasin Blood Bank'),
            T::staff(T::user(T::profile('Other', 'Clerk')), $other),
            BloodUnitStatus::Stored,
        ),
    };

    $page = Livewire::withQueryParams(['unit' => $unit->getKey()])->test(RecordCrossmatch::class);

    $opens ? $page->assertSet('unitSerial', $unit->getKey()) : $page->assertSet('unitSerial', null);
})->with([
    'stored' => ['stored', true],
    'not yet stored' => ['not yet stored', false],
    'past its expiration' => ['past its expiration', false],
    'held elsewhere' => ['held elsewhere', false],
]);

it('records a result for the chosen patient and takes the staff back to the unit (R4.2.5)', function (string $result, BloodUnitAction $action): void {
    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->fillForm(['patient_id' => $this->request->patient_id, 'result' => $result, 'notes' => 'Cell panel clear.'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(BloodUnitResource::getUrl('view', ['record' => $this->unit->getKey()]));

    $row = $this->unit->fresh()->timeline()->where('action', $action)->firstOrFail();

    expect($row->patient_id)->toBe($this->request->patient_id)
        ->and($row->request_id)->toBe($this->request->getKey())
        ->and($row->notes)->toBe('Cell panel clear.');
})->with([
    'compatible' => ['PASSED', BloodUnitAction::PassedCrossmatching],
    'incompatible' => ['FAILED', BloodUnitAction::FailedCrossmatching],
]);

it('starts on the compatible result, recorded now (R4.2.5)', function (): void {
    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('data.result', 'PASSED')
        ->assertSet('data.when', 'now');
});

it('asks for a patient and records nothing without one (R4.2.5)', function (): void {
    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->fillForm(['patient_id' => null])
        ->call('submit')
        ->assertHasFormErrors(['patient_id']);

    expect($this->unit->fresh()->timeline()->whereIn('action', [BloodUnitAction::PassedCrossmatching, BloodUnitAction::FailedCrossmatching])->count())->toBe(0);
});

it('refuses a patient that cannot be chosen, however it got there (R4.2.5)', function (): void {
    $other = T::request($this->bank, $this->staff, 'A', 'POSITIVE');
    T::requestUnit($other);

    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->fillForm(['patient_id' => $other->patient_id, 'result' => 'PASSED'])
        ->call('submit')
        ->assertHasErrors(['data.patient_id']);

    expect($this->unit->fresh()->timeline()->where('action', BloodUnitAction::PassedCrossmatching)->count())->toBe(0);
});

it('unlinks the slot when the result for the patient of the request the unit is linked to is incompatible (R4.2.5)', function (): void {
    $this->slot->update(['status' => RequestUnitStatus::OnSite->value]);
    $this->unit->update(['request_id' => $this->request->getKey(), 'request_unit_id' => $this->slot->getKey()]);

    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->fillForm(['patient_id' => $this->request->patient_id, 'result' => 'FAILED'])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect($this->unit->fresh()->request_unit_id)->toBeNull()
        ->and($this->slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('puts the unit page\'s button on the wizard (R4.2.5)', function (): void {
    Livewire::test(ViewBloodUnit::class, ['record' => $this->unit->getKey()])
        ->assertActionVisible('recordCrossmatch')
        ->assertActionHasUrl('recordCrossmatch', RecordCrossmatch::getUrl(['unit' => $this->unit->getKey()]));
});

it('starts on the patient of the request the unit is reserved for, and on none when it is not reserved (R4.2.5)', function (): void {
    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('data.patient_id', null);

    $this->unit->update(['request_id' => $this->request->getKey(), 'request_unit_id' => $this->slot->getKey()]);

    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('data.patient_id', (string) $this->request->patient_id);
});
