<?php

use App\Actions\ProvisionScarcityThresholdsAction;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\BsfVerifiedFixtures as F;

beforeEach(function (): void {
    F::actingAsAdmin($this);
});

it('creates a verified facility with a full seven-day schedule', function (): void {
    $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    Livewire::test(CreateBsfVerified::class)
        ->fillForm([
            ...F::form(),
            'work_days_and_hrs' => collect($days)
                ->values()
                ->map(fn (string $day, int $index): array => [
                    'day' => $day,
                    'is_24h' => false,
                    'open' => sprintf('%02d:00:00', 8 + $index),
                    'close' => sprintf('%02d:00:00', 17 + $index),
                ])
                ->all(),
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $this->assertDatabaseHas('blood_service_facilities', ['full_name' => 'Ormoc City Blood Bank']);

    $verified = BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail();
    expect($verified->status)->toBe(BsfStatus::Active)
        // R5.4: a new facility is held at the scarcity setup until its admin confirms.
        ->and($verified->scarcity_configured)->toBeFalse()
        ->and($verified->work_days_and_hrs)->toHaveCount(7);
});

/**
 * R3.1 — facility verification auto-provisions one bsf_scarcity_thresholds
 * row per (type × rh_factor × component) combination, so the R5.4 label has
 * a configurable threshold to read from the moment the facility exists.
 */
it('auto-provisions a scarcity threshold row for every inventory combination', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form())
        ->call('create')
        ->assertHasNoFormErrors();

    $verified = BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail();

    $rows = DB::table('bsf_scarcity_thresholds')
        ->where('bsf_verified_id', $verified->id)
        ->get();

    expect($rows)->toHaveCount(32);

    $combinations = $rows
        ->map(fn (object $row): string => "{$row->type}|{$row->rh_factor}|{$row->component}")
        ->sort()
        ->values()
        ->all();

    $expected = [];

    foreach (ProvisionScarcityThresholdsAction::BLOOD_TYPES as $type) {
        foreach (ProvisionScarcityThresholdsAction::RH_FACTORS as $rhFactor) {
            foreach (ProvisionScarcityThresholdsAction::COMPONENTS as $component) {
                $expected[] = "{$type}|{$rhFactor}|{$component}";
            }
        }
    }

    sort($expected);

    expect($combinations)->toBe($expected);
});

it('provisions scarcity thresholds at the schema defaults with no author', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form())
        ->call('create')
        ->assertHasNoFormErrors();

    $verified = BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail();

    $row = DB::table('bsf_scarcity_thresholds')
        ->where('bsf_verified_id', $verified->id)
        ->where('type', 'O')
        ->where('rh_factor', 'NEGATIVE')
        ->where('component', 'PLATELETS')
        ->first();

    expect($row)->not->toBeNull()
        ->and((int) $row->threshold)->toBe(0)

        // The facility has no staff accounts yet at verification time (R3.3),
        // so a never-configured threshold has no author.
        ->and($row->updated_by)->toBeNull();
});

it('rejects a schedule that repeats the same day twice', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm([
            ...F::form(),
            'work_days_and_hrs' => [
                ['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Monday', 'open' => '08:30:00', 'close' => '17:30:00'],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['work_days_and_hrs']);

    expect(BloodServiceFacility::count())->toBe(0);
});

it('starts the work-days repeater full and the donation repeater empty (blood bank)', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(['kind' => BsfKind::BloodBank->value])
        ->assertSchemaStateSet([
            'work_days_and_hrs' => [
                ['day' => 'Sunday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Monday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Tuesday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Wednesday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Thursday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Friday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
                ['day' => 'Saturday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
            ],
            'donation_days_and_hrs' => [],
        ]);

});

it('requires a logo when a facility is created (R3.1, B65)', function (): void {
    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form(['logo_img' => null]))
        ->call('create')
        ->assertHasFormErrors(['logo_img' => 'required']);

    expect(BsfVerified::query()->count())->toBe(0);
});

it('accepts a PNG or JPEG logo and refuses another image type (R3.1, B65)', function (string $file, bool $accepted): void {
    $test = Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form(['logo_img' => UploadedFile::fake()->image($file, 120, 120)]))
        ->call('create');

    $accepted ? $test->assertHasNoFormErrors() : $test->assertHasFormErrors(['logo_img']);

    expect(BsfVerified::query()->count())->toBe($accepted ? 1 : 0);
})->with([
    'png' => ['logo.png', true],
    'jpeg' => ['logo.jpg', true],
    'webp' => ['logo.webp', false],
    'gif' => ['logo.gif', false],
]);

it('does not make a facility already on file with no logo add one when it is edited (R3.1, B65)', function (): void {
    $verified = F::record('Logoless Facility');

    expect($verified->logo_img)->toBeNull();

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->fillForm(['complete_address' => 'Another Street, Ormoc City, Leyte'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh())
        ->complete_address->toBe('Another Street, Ormoc City, Leyte')
        ->logo_img->toBeNull();
});

it('lets the app administrator replace a facility\'s logo but not remove it (R3.1, B65)', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('bsf/logos/has-one.png', 'x');
    $verified = F::record('Has A Logo', ['logo_img' => 'bsf/logos/has-one.png']);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->fillForm(['logo_img' => null])
        ->call('save')
        ->assertHasFormErrors(['logo_img' => 'required']);

    expect($verified->fresh()->logo_img)->toBe('bsf/logos/has-one.png');

    // The uploader replaces the file, so the old one is taken out of the state first, as the browser does.
    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->set('data.logo_img', [])
        ->fillForm(['logo_img' => UploadedFile::fake()->image('new.png', 120, 120)])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh()->logo_img)->not->toBeNull()->not->toBe('bsf/logos/has-one.png');
});
