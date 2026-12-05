<?php

use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Models\BsfVerified;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\BsfVerifiedFixtures as F;

beforeEach(function (): void {
    F::actingAsAdmin($this);
});

it('saves donation_days_and_hrs as null when creating without donation days', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    expect(BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail()->donation_days_and_hrs)->toBeNull();

    $this->assertDatabaseHas('blood_service_facilities', ['display_name' => 'Ormoc City Blood Bank']);
    expect(DB::table('bsf_verified')->value('donation_days_and_hrs'))->toBeNull();
});

it('saves donation_days_and_hrs as null when edit removes all donation days', function (): void {

    $verified = F::record('Edit Debug Facility', ['donation_days_and_hrs' => F::window()]);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->assertFormSet(['full_name' => 'Edit Debug Facility'])
        ->fillForm(F::form([
            'full_name' => 'Edit Debug Facility',
            'donation_days_and_hrs' => [],
        ]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh()->donation_days_and_hrs)->toBeNull();
    expect(DB::table('bsf_verified')->where('id', $verified->id)->value('donation_days_and_hrs'))->toBeNull();
});

it('keeps donation days when editing with a populated schedule', function (): void {

    $verified = F::record('Populated Facility', ['donation_days_and_hrs' => F::window()]);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->fillForm(F::form([
            'full_name' => 'Populated Facility',
            'donation_days_and_hrs' => F::window('Wednesday'),
        ]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh()->donation_days_and_hrs)->toBe(F::window('Wednesday'));
});
