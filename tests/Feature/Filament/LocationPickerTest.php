<?php

use App\Enums\BsfKind;
use App\Filament\Forms\Components\LocationPicker;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\BsfVerifiedFixtures as F;

/*
 * R3.6 — the facility location is set with a pin: latitude/longitude and a
 * complete address are required, the barangay is derived from the pin (never
 * selected), and the picker's server-side search/reverse lookup never blocks
 * saving when the geocoder is down or empty.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Cache::flush();
    RateLimiter::clear('nominatim:global');
    config(['services.nominatim.base_url' => 'https://nominatim.test']);
    Sleep::fake();
});

function pinnedForm(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'Philippine Red Cross Ormoc City Chapter',
        'display_name' => 'Philippine Red Cross Ormoc City Chapter',
        'kind' => BsfKind::BloodBank->value,
        // Red Cross, San Pablo Street: nearest barangay centroid is "Barangay South".
        'latitude' => 11.004237,
        'longitude' => 124.61129,
        'complete_address' => 'San Pablo Street, Barangay South, Ormoc City, Leyte',
        // B65: a facility is created with a logo.
        'logo_img' => F::logo(),
    ], $overrides);
}

function createFacilityThroughForm(array $overrides = []): Testable
{
    $test = Livewire::test(CreateBsfVerified::class)
        ->fillForm(pinnedForm($overrides))
        ->call('create');

    return $test;
}

it('offers a location picker and no barangay select on the facility form (R3.6)', function (): void {
    $component = Livewire::test(CreateBsfVerified::class)
        ->assertFormFieldExists('latitude', fn ($field): bool => $field instanceof LocationPicker)
        ->assertFormFieldExists('longitude')
        ->assertFormFieldExists('complete_address')
        ->assertFormFieldDoesNotExist('barangay_id');

    expect($component->html())
        ->toContain('z-0 h-80 w-full rounded-lg border')
        ->not->toContain('style="height: 20rem;')
        ->not->toContain('x-bind:style="busy');
});

it('derives the barangay from the pin when a facility is created (R3.6/R2.8)', function (): void {
    createFacilityThroughForm()->assertHasNoFormErrors();

    $verified = BsfVerified::query()->where('display_name', 'Philippine Red Cross Ormoc City Chapter')->firstOrFail();

    expect($verified->barangay->name)->toBe('Barangay South')
        ->and($verified->barangay->cityMunicipality->name)->toBe('Ormoc City')
        ->and($verified->barangay->cityMunicipality->province->name)->toBe('Leyte')
        ->and((float) $verified->latitude)->toBe(11.004237)
        ->and((float) $verified->longitude)->toBe(124.61129)
        ->and($verified->complete_address)->toBe('San Pablo Street, Barangay South, Ormoc City, Leyte');
});

it('re-derives the barangay when the pin moves (R3.6)', function (): void {
    createFacilityThroughForm();
    $verified = BsfVerified::query()->firstOrFail();

    // Ormoc District Hospital's position: nearest centroid is "Cogon Combado".
    $verified->update(['latitude' => 11.02262, 'longitude' => 124.60315]);

    expect($verified->fresh()->barangay->name)->toBe('Cogon Combado');
});

it('keeps the barangay when only other fields change (R3.6)', function (): void {
    createFacilityThroughForm();
    $verified = BsfVerified::query()->firstOrFail();
    $barangayId = $verified->barangay_id;

    $verified->update(['display_name' => 'Red Cross Ormoc']);

    expect($verified->fresh()->barangay_id)->toBe($barangayId);
});

it('does not override a barangay that was set explicitly in the same save (R3.6)', function (): void {
    createFacilityThroughForm();
    $verified = BsfVerified::query()->firstOrFail();
    $other = $verified->barangay->replicate();
    $other->name = 'Chosen Elsewhere';
    $other->save();

    $verified->update(['latitude' => 11.02262, 'longitude' => 124.60315, 'barangay_id' => $other->id]);

    expect($verified->fresh()->barangay_id)->toBe($other->id);
});

it('requires a pin and a complete address (R3.6)', function (): void {
    createFacilityThroughForm(['latitude' => null, 'longitude' => null, 'complete_address' => ''])
        ->assertHasFormErrors(['latitude' => 'required', 'complete_address' => 'required']);

    expect(BsfVerified::query()->count())->toBe(0);
});

it('rejects a pin outside the Philippines, including swapped coordinates (R3.6)', function (): void {
    createFacilityThroughForm(['latitude' => 51.5, 'longitude' => -0.12])
        ->assertHasFormErrors(['latitude']);

    createFacilityThroughForm(['latitude' => 124.61129, 'longitude' => 11.004237])
        ->assertHasFormErrors(['latitude']);

    expect(BsfVerified::query()->count())->toBe(0);
});

it('lets staff save with a hand-typed address when the geocoder has nothing (R3.6)', function (): void {
    Http::fake(['nominatim.test/*' => Http::response([])]);

    expect(LocationPicker::make('latitude')->search('A place OSM has never heard of'))
        ->toBe(['results' => []]);

    createFacilityThroughForm(['complete_address' => 'Hand-typed address, Ormoc City'])->assertHasNoFormErrors();

    expect(BsfVerified::query()->firstOrFail()->complete_address)->toBe('Hand-typed address, Ormoc City');
});

it('returns an error message instead of throwing when the geocoder is down (R3.6)', function (): void {
    Http::fake(['nominatim.test/*' => Http::response('', 503)]);

    $result = LocationPicker::make('latitude')->search('Ormoc District Hospital');

    expect($result)->toHaveKey('error')->and($result)->not->toHaveKey('results');
});

it('does not reverse-geocode a pin outside the Philippines (R3.6)', function (): void {
    Http::fake();

    expect(LocationPicker::make('latitude')->reverse(51.5, -0.12))->toBe(['label' => null]);

    Http::assertNothingSent();
});

it('reverse-geocodes a dropped pin to a prefilled address (R3.6)', function (): void {
    Http::fake(['nominatim.test/reverse*' => Http::response(['display_name' => 'San Pablo Street, Ormoc City'])]);

    expect(LocationPicker::make('latitude')->reverse(11.004237, 124.61129))
        ->toBe(['label' => 'San Pablo Street, Ormoc City']);
});
