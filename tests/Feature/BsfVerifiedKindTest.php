<?php

use App\Enums\BsfKind;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Livewire\Livewire;
use Tests\Support\BsfVerifiedFixtures as F;

/*
 * The facility kind is a radio (Blood Station by default), and donation hours
 * exist only for a blood bank: a blood station cannot record donations
 * (R4.4/R5.3), so it has none.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function kindFormBase(array $overrides = []): array
{
    return [
        'full_name' => 'Kind Test Facility',
        'display_name' => 'Kind Test Facility',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        // B65: a facility is created with a logo.
        'logo_img' => F::logo(),
        ...$overrides,
    ];
}

function bankSchedule(): array
{
    return [['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00']];
}

it('offers the facility kind as a radio that defaults to Blood Station', function (): void {
    Livewire::test(CreateBsfVerified::class)
        ->assertFormFieldExists('kind', fn ($field): bool => $field instanceof Radio)
        ->assertSchemaStateSet(['kind' => BsfKind::BloodStation]);
});

it('shows or hides the donation hours in the browser from the kind radio, with no server round trip', function (): void {

    $test = Livewire::test(CreateBsfVerified::class);
    $html = $test->html();
    $donation = $test->instance()->getSchema('form')->getFlatComponents(withHidden: true)['operating-hours.donation_days_and_hrs'];

    // Rendered for everyone and toggled client-side (x-show); never wire:model.live,
    // which would round-trip to the server on every change of the radio.
    expect($donation->getVisibleJs())->toBe("\$get('kind') === 'BLOOD_BANK'")
        ->and($html)->toContain("\$get('kind') === 'BLOOD_BANK'")
        ->and($html)->not->toMatch('/wire:model\.live="data\.kind"/');
});

it('saves a new blood station with no donation hours', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(kindFormBase())
        ->call('create')
        ->assertHasNoFormErrors();

    $verified = BsfVerified::query()->where('display_name', 'Kind Test Facility')->firstOrFail();

    expect($verified->kind)->toBe(BsfKind::BloodStation)
        ->and($verified->donation_days_and_hrs)->toBeNull();
});

it('keeps donation hours for a blood bank', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(kindFormBase(['kind' => BsfKind::BloodBank->value, 'donation_days_and_hrs' => bankSchedule()]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(BsfVerified::query()->where('display_name', 'Kind Test Facility')->firstOrFail()->donation_days_and_hrs)
        ->toBe(bankSchedule());
});

it('never stores donation hours on a blood station, whatever writes the row', function (): void {
    $verified = BsfVerified::factory()->create([
        'kind' => BsfKind::BloodStation->value,
        'display_name' => 'Station With Hours',
        'donation_days_and_hrs' => bankSchedule(),
    ]);

    expect($verified->fresh()->donation_days_and_hrs)->toBeNull();
});
