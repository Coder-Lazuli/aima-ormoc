<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BsfVerifiedFixtures as F;

/*
 * Facility form simplifications: no status field (suspend, reactivate and
 * decommission are list actions); the operating-hours day is a select limited to
 * weekdays not already added, with no reorder column.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function formBase(array $overrides = []): array
{
    return [
        'full_name' => 'Form Test Facility',
        'display_name' => 'Form Test Facility',
        'kind' => BsfKind::BloodStation->value,
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        // B65: a facility is created with a logo.
        'logo_img' => F::logo(),
        ...$overrides,
    ];
}

it('has no status field on the edit form', function (): void {
    $verified = BsfVerified::factory()->create(['display_name' => 'Form Test Facility']);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->assertFormFieldDoesNotExist('status');
});

it('does not let the kind of an existing facility be changed from the edit form (B63)', function (): void {
    $verified = BsfVerified::factory()->create(['display_name' => 'Form Test Facility', 'kind' => BsfKind::BloodBank->value]);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->assertFormFieldIsDisabled('kind')
        ->fillForm(['kind' => BsfKind::BloodStation->value, 'display_name' => 'Form Test Facility (renamed)'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh()->kind)->toBe(BsfKind::BloodBank);
});

it('leaves a suspended facility suspended when it is edited', function (): void {

    $verified = BsfVerified::factory()->create([
        'display_name' => 'Form Test Facility',
        'status' => BsfStatus::Suspended->value,
        'kind' => BsfKind::BloodStation->value,
    ]);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->fillForm(['display_name' => 'Form Test Facility (renamed)'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh()->status)->toBe(BsfStatus::Suspended)
        ->and($verified->fresh()->display_name)->toBe('Form Test Facility (renamed)');
});

it('keeps the week starting on Sunday, in order, however the days were entered', function (): void {
    Livewire::test(CreateBsfVerified::class)
        ->fillForm(formBase([
            'work_days_and_hrs' => [
                ['day' => 'Saturday', 'is_24h' => true],
                ['day' => 'Monday', 'is_24h' => true],
                ['day' => 'Sunday', 'is_24h' => true],
            ],
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(array_column(BsfVerified::query()->firstOrFail()->work_days_and_hrs, 'day'))->toBe(['Sunday', 'Monday', 'Saturday']);
});
