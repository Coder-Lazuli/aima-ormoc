<?php

use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\Unverified\Pages\CreateUnverifiedFacility;
use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.2 — the placeholder form asks before adding a facility that looks like
 * one that already exists, and only then lets it through.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->admin = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, BsfStaffRole::Administrator->value);

    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);

    Auth::guard('facility')->login($this->admin->user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->bank);
});

it('stops a look-alike name, shows the confirmation, and adds it once confirmed (R3.2)', function (): void {
    $page = Livewire::test(CreateUnverifiedFacility::class)
        ->fillForm(['full_name' => 'Gatchalian Medical Ctr'])
        ->call('create');

    expect(BloodServiceFacility::where('full_name', 'Gatchalian Medical Ctr')->exists())->toBeFalse()
        ->and($page->get('suspectedDuplicate'))->toBeTrue();

    // The warning sits on the name field, not in a separate notification.
    $page->assertHasErrors(['data.full_name']);

    $page->fillForm(['full_name' => 'Gatchalian Medical Ctr', 'confirmed_distinct' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(BloodServiceFacility::where('full_name', 'Gatchalian Medical Ctr')->exists())->toBeTrue();
});
