<?php

use App\Filament\Facility\Resources\BloodUnits\Pages\CreateBloodUnit;
use App\Filament\Forms\Components\FacilityPicker;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.2 — the facility picker on the add-unit-from-outside form: it lists
 * verified and unverified facilities, finds near spellings, and adds an
 * unverified one in place through the same guarded action.
 */

/** The names an option list offers, read out of the mark and name each option now is (B99). */
function pickerNames(array $options): array
{
    return collect($options)->map(fn (string $label): string => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('#<span aria-hidden="true">.*?</span>#s', '', $label))))))->values()->all();
}

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);

    $this->verified = BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);

    $outside = BloodServiceFacility::create(['full_name' => 'Albuera Rural Health Unit', 'display_name' => 'Albuera RHU']);
    BsfUnverified::create(['bsf_id' => $outside->id]);
    $this->outside = $outside;
});

it('lists verified and unverified facilities, marking the unverified ones (R3.2)', function (): void {
    $options = pickerNames(FacilityPicker::make()->getOptions());

    expect($options)->toContain('Gatchalian Medical Center')
        ->and($options)->toContain('Albuera RHU (unverified)');
});

it('offers as a destination an active verified facility, or an unverified one, and never this facility (R3.1, R3.2, R4.1, R4.2.7)', function (): void {
    $decommissioned = BsfVerified::factory()->create(['display_name' => 'Decommissioned Medical Center', 'status' => 'DECOMMISSIONED']);
    $suspended = BsfVerified::factory()->create(['display_name' => 'Suspended Medical Center', 'status' => 'SUSPENDED']);
    $frozen = BloodServiceFacility::create(['full_name' => 'Frozen Station', 'display_name' => 'Frozen Station', 'name_key' => null]);
    BsfUnverified::create(['bsf_id' => $frozen->id, 'promoted_to_bsf_verified_id' => $this->verified->getKey(), 'promoted_at' => now()]);

    $offered = pickerNames(FacilityPicker::destination('destination_bsf_id')->getOptions());

    expect($offered)->toContain('Gatchalian Medical Center')
        ->and($offered)->not->toContain('Suspended Medical Center')
        ->and($offered)->toContain('Albuera RHU (unverified)')
        ->and($offered)->not->toContain('Decommissioned Medical Center')
        ->and($offered)->not->toContain('Frozen Station')
        ->and($offered)->not->toContain('Ormoc Blood Bank');
});

it('offers only unverified facilities for a paper request (R3.2, R5.2)', function (): void {
    $picker = FacilityPicker::destination('paper_facility_id', unverifiedOnly: true);

    expect(pickerNames($picker->getOptions()))->toContain('Albuera RHU (unverified)')
        ->and(pickerNames($picker->getOptions()))->not->toContain('Gatchalian Medical Center')
        ->and($picker->getSearchResults('Gatchalian'))->toBe([]);
});

it('finds a facility by a fragment of its name or a near spelling (R3.2)', function (): void {
    $picker = FacilityPicker::make();

    expect(pickerNames($picker->getSearchResults('Albuera')))->toContain('Albuera RHU (unverified)')
        ->and(pickerNames($picker->getSearchResults('Gatchalian Medcal Center')))->toContain('Gatchalian Medical Center')
        ->and(pickerNames($picker->getSearchResults('Gatchalian Medical Ctr')))->toContain('Gatchalian Medical Center')
        ->and($picker->getSearchResults('zzz nothing'))->toBe([]);
});

it('accepts an unverified facility as the source of an added unit (R3.2)', function (): void {
    Livewire::test(CreateBloodUnit::class)
        ->set('step', 'new')
        ->fillForm([
            'blood_type' => 'O+',
            'component' => 'WHOLE_BLOOD',
            'anticoagulant' => 'CPDA_1',
            'source_bsf_id' => $this->outside->getKey(),
            'collection' => now()->subDays(3),
            'expiration' => now()->addDays(32),
            'max_approx_volume_ml' => 450,
            'current_approx_volume_ml' => 450,
            'min_temp_c' => 2,
            'max_temp_c' => 6,
            'non_reactive_confirmed' => true,
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(BloodUnit::query()->sole()->source_bsf_id)->toBe($this->outside->getKey());
});

it('adds a new unverified facility in place and selects it (R3.2)', function (): void {
    Livewire::test(CreateBloodUnit::class)->set('step', 'new')
        ->callAction(
            TestAction::make('createOption')->schemaComponent('source_bsf_id', schema: 'form'),
            ['full_name' => 'Kananga Community Clinic'],
        )
        ->assertHasNoFormErrors();

    expect(BloodServiceFacility::where('display_name', 'Kananga Community Clinic')->exists())->toBeTrue()
        ->and(BsfUnverified::query()->whereHas('bsf', fn ($q) => $q->where('display_name', 'Kananga Community Clinic'))->exists())->toBeTrue();
});

it('refuses an exact duplicate in the add dialog (R3.2)', function (): void {
    $before = BloodServiceFacility::query()->count();

    Livewire::test(CreateBloodUnit::class)->set('step', 'new')
        ->callAction(
            TestAction::make('createOption')->schemaComponent('source_bsf_id', schema: 'form'),
            ['full_name' => 'gatchalian  MEDICAL center'],
        )
        ->assertHasFormErrors();

    expect(BloodServiceFacility::query()->count())->toBe($before);
});

it('holds a look-alike in the add dialog until it is confirmed (R3.2)', function (): void {
    $page = Livewire::test(CreateBloodUnit::class)->set('step', 'new');

    $page->callAction(
        TestAction::make('createOption')->schemaComponent('source_bsf_id', schema: 'form'),
        ['full_name' => 'Gatchalian Medical Ctr'],
    )->assertHasFormErrors();

    expect(BloodServiceFacility::where('display_name', 'Gatchalian Medical Ctr')->exists())->toBeFalse();

    $page->callAction(
        TestAction::make('createOption')->schemaComponent('source_bsf_id', schema: 'form'),
        ['full_name' => 'Gatchalian Medical Ctr', 'confirmed_distinct' => true],
    )->assertHasNoFormErrors();

    expect(BloodServiceFacility::where('display_name', 'Gatchalian Medical Ctr')->exists())->toBeTrue();
});

it('does not offer the confirmation for an exact duplicate, only for a look-alike (R3.2)', function (): void {
    $action = TestAction::make('createOption')->schemaComponent('source_bsf_id', schema: 'form');

    Livewire::test(CreateBloodUnit::class)->set('step', 'new')
        ->mountAction($action)
        ->setActionData(['full_name' => 'Gatchalian Medical Center'])
        ->assertSchemaComponentHidden('confirmed_distinct', 'mountedActionSchema0');

    Livewire::test(CreateBloodUnit::class)->set('step', 'new')
        ->mountAction($action)
        ->setActionData(['full_name' => 'Gatchalian Medical Ctr'])
        ->assertSchemaComponentVisible('confirmed_distinct', 'mountedActionSchema0');
});
