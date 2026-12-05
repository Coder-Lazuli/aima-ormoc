<?php

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\RecordCrossmatch;
use App\Filament\Facility\Resources\Patients\Pages\ViewPatient;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Facility\Resources\Patients\RelationManagers\PatientCrossmatchesRelationManager;
use App\Models\Patient;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.5 (B172, stage 2) — a crossmatch is recorded from the patient's own page too: Record crossmatch finds the unit in a search
| field and carries on in the unit page's wizard with the patient already chosen; the page's Crossmatches tab lists what was recorded.
| The page is the administrators' (R5.6).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->adminUser = T::user(T::profile('Admin', 'Blood'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);

    $this->request = T::request($this->bank, $this->admin);
    $this->slot = T::requestUnit($this->request);
    $this->patient = Patient::query()->findOrFail($this->request->patient_id);
    $this->unit = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
});

it('has Record crossmatch on the patient page, opening the wizard at once, and disabled with the reason when nothing can be crossmatched for them (R4.2.5)', function (): void {
    Livewire::test(ViewPatient::class, ['record' => $this->patient->getKey()])
        ->assertActionEnabled('recordCrossmatch')
        ->assertActionHasUrl('recordCrossmatch', RecordCrossmatch::getUrl(['patient' => $this->patient->getKey()]));

    $this->request->update(['status' => 'CANCELLED']);

    Livewire::test(ViewPatient::class, ['record' => $this->patient->getKey()])->assertActionDisabled('recordCrossmatch');
});

it('opens from the patient on the unit step, the unit linked to a request of the patient already chosen, and on no unit when none is (R4.2.5)', function (): void {
    Livewire::withQueryParams(['patient' => (string) $this->patient->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('fromPatientId', $this->patient->getKey())
        ->assertSet('unitSerial', null)
        ->assertSet('data.units', []);

    $linked = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['expiration' => now()->addDays(30)]);
    $linked->update(['request_id' => $this->request->getKey(), 'request_unit_id' => $this->slot->getKey()]);

    Livewire::withQueryParams(['patient' => (string) $this->patient->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('data.units', [$linked->getKey()]);
});

it('does not open for a patient who is blocked or has no open request, and goes back to their page (R4.2.5)', function (): void {
    $this->request->update(['status' => 'CANCELLED']);

    Livewire::withQueryParams(['patient' => (string) $this->patient->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('fromPatientId', null)
        ->assertRedirect(PatientResource::getUrl('view', ['record' => $this->patient->getKey()]));
});

it('lists the units that can be chosen, and finds or scans one only among those that can be crossmatched with the patient (R4.2.5)', function (): void {
    $other = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['type' => 'A']);
    $waiting = T::unit($this->bank, $this->admin, BloodUnitStatus::Quarantined);
    $withDin = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['external_din' => 'DIN-9001', 'external_product_code' => 'E0001']);

    $page = Livewire::withQueryParams(['patient' => (string) $this->patient->getKey()])->test(RecordCrossmatch::class)->instance();

    $listed = collect($page->openUnits()['cards'])->pluck('serial')->all();
    $found = $page->openUnits(0, substr($other->getKey(), 0, 12))['cards'];

    expect($listed)->toContain($this->unit->getKey(), $withDin->getKey())
        ->and($listed)->not->toContain($other->getKey(), $waiting->getKey())
        // Typed, a unit that cannot be chosen is found with the reason.
        ->and($found[0]['blocked'])->toContain('blood type')
        ->and($page->checkScan('serial', $this->unit->getKey(), null, null)['ok'])->toBeTrue()
        ->and($page->checkScan('serial', $other->getKey(), null, null))->toMatchArray(['ok' => false])
        ->and($page->checkScan('serial', $waiting->getKey(), null, null)['reason'])->toContain('stored unit')
        ->and($page->checkScan('serial', 'DIN-9001', null, null))->toMatchArray(['ok' => false, 'needsProduct' => true])
        ->and($page->checkScan('label', null, 'DIN-9001', 'E0001', [])['ok'])->toBeTrue()
        ->and($page->checkScan('serial', 'no-such-number', null, null))->toMatchArray(['ok' => false]);
});

it('records the result for the chosen unit and the patient, skipping the patient step, and returns to the patient (R4.2.5)', function (): void {
    Livewire::withQueryParams(['patient' => (string) $this->patient->getKey()])->test(RecordCrossmatch::class)
        ->fillForm(['units' => [$this->unit->getKey()], 'result' => 'FAILED'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(PatientResource::getUrl('view', ['record' => $this->patient->getKey()]));

    $row = $this->unit->fresh()->timeline()->where('action', BloodUnitAction::FailedCrossmatching)->firstOrFail();

    expect($row->patient_id)->toBe($this->patient->getKey());
});

it('asks for a unit, one only, and refuses one that cannot be crossmatched with the patient, however it got there (R4.2.5)', function (): void {
    $other = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['type' => 'A']);
    $page = fn () => Livewire::withQueryParams(['patient' => (string) $this->patient->getKey()])->test(RecordCrossmatch::class);

    $page()->fillForm(['units' => []])->call('submit')->assertHasFormErrors(['units']);
    $page()->fillForm(['units' => [$this->unit->getKey(), T::unit($this->bank, $this->admin, BloodUnitStatus::Stored)->getKey()]])->call('submit')->assertHasFormErrors(['units']);
    $page()->fillForm(['units' => [$other->getKey()]])->call('submit')->assertHasFormErrors(['units']);

    expect($this->unit->fresh()->timeline()->whereIn('action', [BloodUnitAction::PassedCrossmatching, BloodUnitAction::FailedCrossmatching])->count())->toBe(0);
});

it('opens from a unit on the patient step, with no unit step, as before (R4.2.5)', function (): void {
    Livewire::withQueryParams(['unit' => $this->unit->getKey()])->test(RecordCrossmatch::class)
        ->assertSet('unitSerial', $this->unit->getKey())
        ->assertSet('fromPatientId', null)
        ->fillForm(['patient_id' => (string) $this->patient->getKey(), 'result' => 'PASSED'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(BloodUnitResource::getUrl('view', ['record' => $this->unit->getKey()]));
});

it('lists the patient\'s crossmatches on their page, newest first, and no other patient\'s (R4.2.5)', function (): void {
    $other = T::request($this->bank, $this->admin);
    T::requestUnit($other);
    $second = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    foreach ([[$this->unit, $this->patient, 'PASSED'], [$second, $this->patient, 'FAILED'], [$this->unit, Patient::query()->findOrFail($other->patient_id), 'FAILED']] as [$unit, $patient, $result]) {
        app(RecordCrossmatchResultAction::class)->handle($unit->fresh(), $patient->getKey(), $result, $this->admin);
    }

    $rows = $this->patient->crossmatches()->orderByDesc('id')->get();

    Livewire::test(PatientCrossmatchesRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
        ->assertCanSeeTableRecords($rows, inOrder: true)
        ->assertCountTableRecords(2)
        ->assertTableColumnStateSet('action', 'Incompatible', $rows->first())
        ->assertTableColumnStateSet('action', 'Compatible', $rows->last());
});
