<?php

use App\Actions\CreateUnverifiedFacilityAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Unverified\Pages\ListUnverifiedFacilities;
use App\Models\BsfUnverified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.2 — the registering facility's staff see "Correct name" on a placeholder
 * only while they are allowed to use it.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();

    $this->actingAs(User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]));

    $this->bankA = T::facility('Ormoc Blood Bank');
    $this->staffA = T::staff(T::user(T::profile('Ana', 'Staff')), $this->bankA, 'STAFF');
    $this->bankB = T::facility('Other Blood Bank');
    $this->staffB = T::staff(T::user(T::profile('Ben', 'Staff')), $this->bankB, 'STAFF');

    $this->placeholder = app(CreateUnverifiedFacilityAction::class)->handle('Kananga Helth Center', $this->staffA);
});

function signInToFacilityPanel($staff, $tenant): void
{
    Auth::guard('facility')->login($staff->user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);
}

it('shows Correct name to the registering facility and saves the correction (R3.2)', function (): void {
    signInToFacilityPanel($this->staffA, $this->bankA);

    Livewire::test(ListUnverifiedFacilities::class)
        ->assertTableActionVisible('rename', $this->placeholder)
        ->callTableAction('rename', $this->placeholder, ['full_name' => 'Kananga Health Center']);

    expect(BsfUnverified::find($this->placeholder->getKey())->display_name)->toBe('Kananga Health Center');
});

it('hides Correct name from another facility (R3.2)', function (): void {
    signInToFacilityPanel($this->staffB, $this->bankB);

    Livewire::test(ListUnverifiedFacilities::class)
        ->assertTableActionHidden('rename', $this->placeholder);
});

it('disables Correct name, with the reason, once another facility refers to the placeholder (R3.2, B92)', function (): void {
    T::unit($this->bankB, $this->staffB, BloodUnitStatus::Stored, ['source_bsf_id' => $this->placeholder->bsf_id]);

    signInToFacilityPanel($this->staffA, $this->bankA);

    Livewire::test(ListUnverifiedFacilities::class)
        ->assertTableActionDisabledWithReason('rename', $this->placeholder);
});

it('offers the confirmation only after the new name looked like another facility (R3.2)', function (): void {
    app(CreateUnverifiedFacilityAction::class)->handle('Gatchalian Medical Center', $this->staffA);
    signInToFacilityPanel($this->staffA, $this->bankA);

    $page = Livewire::test(ListUnverifiedFacilities::class)
        ->mountTableAction('rename', $this->placeholder)
        ->assertSchemaComponentHidden('confirmed_distinct', 'mountedActionSchema0')
        ->setTableActionData(['full_name' => 'Gatchalian Medical Ctr'])
        ->callMountedTableAction()
        ->assertHasErrors(['mountedActions.0.data.full_name'])
        ->assertSchemaComponentVisible('confirmed_distinct', 'mountedActionSchema0');

    expect($this->placeholder->fresh()->display_name)->toBe('Kananga Helth Center');
});
