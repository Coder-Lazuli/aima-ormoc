<?php

use App\Models\BarangayRegistered;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Factories\RegisteredLocation;
use Filament\Facades\Filament;

beforeEach(function (): void {

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});
function verifiedAddressBsf(): BsfVerified
{
    // RegisteredLocation owns the Leyte / Ormoc City rows (unique per province),
    // so reuse its city and give this test its own barangay, whose composed
    // address the assertions below depend on.
    $barangay = BarangayRegistered::create([
        'citymunicipality_id' => RegisteredLocation::cityId(),
        'name' => 'Cogon',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
    ]);

    return BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => 'ACTIVE',
        'display_name' => 'Ormoc City Blood Bank',
        'barangay_id' => $barangay->id,
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);
}

it('composes the full address from barangay, city and province', function (): void {
    expect(verifiedAddressBsf()->address)
        ->toBe('Cogon, Ormoc City, Leyte');
});
