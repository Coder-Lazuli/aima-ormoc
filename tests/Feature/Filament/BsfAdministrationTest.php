<?php

use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Widgets\BloodServiceFacilitiesStatsWidget;
use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

it('counts verified facilities broken down by kind in the dashboard stats', function (): void {
    $active = BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => 'ACTIVE',
        'display_name' => 'Active BSF',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);
    BsfVerified::factory()->create([
        'kind' => 'BLOOD_STATION',
        'status' => 'DECOMMISSIONED',
        'display_name' => 'Decommissioned BSF',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);

    // An unverified record needs its own facility row, and the real schema
    // makes both created_by columns real foreign keys, so a user has to exist.
    $creator = User::factory()->create();
    $unverifiedFacility = BloodServiceFacility::create([
        'full_name' => 'Unverified BSF',
        'created_by' => $creator->id,
        'updated_by' => $creator->id,
    ]);
    BsfUnverified::create([
        'bsf_id' => $unverifiedFacility->id,
        'display_name' => 'Unverified BSF',
        'created_by' => $creator->id,
    ]);

    $method = new ReflectionMethod(BloodServiceFacilitiesStatsWidget::class, 'getItems');
    $stats = $method->invoke(new BloodServiceFacilitiesStatsWidget);

    expect(array_map(static fn ($stat): mixed => $stat->getValue(), $stats))
        ->toBe([1.0, 1.0])
        ->and($active->status->value)->toBe('ACTIVE');

    $this->actingAs($creator);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(BloodServiceFacilitiesStatsWidget::class)
        ->assertSee('Verified BSF: 2')
        ->assertSee('Blood Banks')
        ->assertSee('Blood Stations')
        ->assertSee('50%')
        ->assertSeeHtml('aria-label="Breakdown"');
});

it('separates decommissioned records from the verified resource', function (): void {
    BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => 'ACTIVE',
        'display_name' => 'Active BSF',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);
    BsfVerified::factory()->create([
        'kind' => 'BLOOD_STATION',
        'status' => 'DECOMMISSIONED',
        'display_name' => 'Decommissioned BSF',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);

    expect(BsfVerifiedResource::getEloquentQuery()->pluck('display_name')->all())
        ->toBe(['Active BSF'])
        ->and(BsfDecommissionedResource::getEloquentQuery()->pluck('display_name')->all())
        ->toBe(['Decommissioned BSF']);
});
