<?php

use App\Enums\BsfKind;
use App\Filament\Forms\Components\ScheduleEditor;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The operating-hours editor runs in the browser (no server round trip while
 * rows are added, removed, re-dayed or switched to 24 hours); everything is
 * validated here, on submit, and stored in the column's existing shape.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function scheduleFormBase(array $overrides = []): array
{
    return [
        'full_name' => 'Schedule Test Facility',
        'display_name' => 'Schedule Test Facility',
        'kind' => BsfKind::BloodBank->value,
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        ...$overrides,
    ];
}

it('keeps a legacy windowed row windowed and fills in missing keys when loading (hydrate)', function (): void {
    expect(ScheduleEditor::hydrate([['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00'], ['day' => 'Tuesday', 'is_24h' => true]]))
        ->toBe([
            ['day' => 'Monday', 'is_24h' => false, 'open' => '08:00:00', 'close' => '17:00:00'],
            ['day' => 'Tuesday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
        ])
        ->and(ScheduleEditor::hydrate(null))->toBe([]);
});

it('stores a 24-hour row without times and a windowed row with normalised times (dehydrate)', function (): void {
    expect(ScheduleEditor::dehydrate([
        ['day' => 'Monday', 'is_24h' => true, 'open' => '08:00:00', 'close' => '17:00:00'],
        ['day' => 'Tuesday', 'is_24h' => false, 'open' => '09:30', 'close' => '17:45:10'],
    ]))->toBe([
        ['day' => 'Monday', 'is_24h' => true],
        ['day' => 'Tuesday', 'open' => '09:30:00', 'close' => '17:45:10'],
    ]);
});

it('accepts valid schedules, including overnight windows and a full week (validate)', function (): void {
    $week = array_map(fn (string $day): array => ['day' => $day, 'is_24h' => true], ScheduleEditor::DAYS);

    expect(ScheduleEditor::validate([]))->toBe([])
        ->and(ScheduleEditor::validate($week))->toBe([])
        ->and(ScheduleEditor::validate([['day' => 'Monday', 'is_24h' => false, 'open' => '09:00:00', 'close' => '02:00:00']]))->toBe([]);
});

it('names the problem and the day for each invalid row (validate)', function (): void {
    $errors = ScheduleEditor::validate([
        ['day' => 'Monday', 'is_24h' => false, 'open' => '08:00:00', 'close' => '17:00:00'],
        ['day' => 'Monday', 'is_24h' => true],
        ['day' => 'Funday', 'is_24h' => true],
        ['day' => 'Tuesday', 'is_24h' => false, 'open' => '08:00:00', 'close' => '08:00:00'],
        ['day' => 'Wednesday', 'is_24h' => false, 'open' => '', 'close' => '17:00:00'],
        ['day' => 'Thursday', 'is_24h' => false, 'open' => '25:00', 'close' => '17:00'],
    ]);

    expect($errors)->toBe([
        'Monday appears more than once. Each day can only be listed once.',
        'Row 3: choose a day of the week.',
        'Tuesday: Closes must be at a different time from Opens — use "Open 24 hours" for a full-day schedule.',
        'Wednesday: Opens and Closes are required unless the day is open 24 hours.',
        'Thursday: Opens and Closes are required unless the day is open 24 hours.',
    ]);
});

it('rejects more than one row per weekday in total (validate)', function (): void {
    $eight = array_map(fn (int $i): array => ['day' => ScheduleEditor::DAYS[$i % 7], 'is_24h' => true], range(0, 7));

    expect(ScheduleEditor::validate($eight))->toContain('There can be at most one row for each day of the week.');
});

it('rejects a non-weekday day when the form is submitted (R3.1)', function (): void {
    Livewire::test(CreateBsfVerified::class)
        ->fillForm(scheduleFormBase([
            'work_days_and_hrs' => [['day' => 'Funday', 'is_24h' => true]],
        ]))
        ->call('create')
        ->assertHasFormErrors(['work_days_and_hrs']);

    expect(BsfVerified::query()->count())->toBe(0);
});

it('renders the editors client-side, with no Filament repeater and no server round trip (R3.1)', function (): void {
    $html = Livewire::test(CreateBsfVerified::class)->html();

    // Both editors are plain Alpine state; none of the old per-row server actions or
    // live bindings remain, so add / remove / day change / 24h / counter cost no request.
    expect(substr_count($html, 'bsf-schedule-editor'))->toBe(2)
        ->and($html)->not->toContain('fi-fo-table-repeater')
        ->and($html)->not->toContain('mountAction')
        ->and($html)->not->toMatch('/wire:model\.live="data\.(work|donation)_days_and_hrs/')
        ->and($html)->toContain('Add day')
        ->and($html)->toContain('x-text="rows.length"')
        ->and($html)->toContain('overflow-x-auto p-0.5')
        ->and($html)->toContain('grid-cols-[minmax(8rem,1.2fr)_4rem_minmax(7rem,1fr)_minmax(7rem,1fr)_2.5rem]')
        ->and($html)->not->toContain('style="display: grid; grid-template-columns:');
});

it('defaults new work rows to 24 hours when creating, but not when editing (R3.1)', function (): void {
    $create = Livewire::test(CreateBsfVerified::class)->html();

    // Work days: new rows are 24-hour; donation hours: windowed.
    expect(substr_count($create, 'new24h: true'))->toBe(1)
        ->and(substr_count($create, 'new24h: false'))->toBe(1);

    $verified = BsfVerified::factory()->create([
        'display_name' => 'Edit Me',
        'kind' => BsfKind::BloodBank->value,
        'work_days_and_hrs' => [['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00']],
    ]);

    $edit = Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])->html();

    expect($edit)->not->toContain('new24h: true');
});

it('caps the logo at 1 MB, checked in the browser and again on the server (R3.1)', function (): void {
    $logo = collect(Livewire::test(CreateBsfVerified::class)->instance()->getSchema('form')->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => $component instanceof FileUpload);

    expect($logo->getMaxSize())->toBe(1024);

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(scheduleFormBase(['logo_img' => UploadedFile::fake()->image('logo.png')->size(2000)]))
        ->call('create')
        ->assertHasFormErrors(['logo_img']);

    expect(BsfVerified::query()->count())->toBe(0);
});

it('lists the week Sunday first and sorts rows into that order (hydrate)', function (): void {
    expect(ScheduleEditor::DAYS)->toBe(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'])
        ->and(array_column(ScheduleEditor::hydrate([['day' => 'Saturday'], ['day' => 'Monday'], ['day' => 'Sunday']]), 'day'))
        ->toBe(['Sunday', 'Monday', 'Saturday']);
});

it('previews a saved logo from the request host, as a full URL, so it loads off APP_URL (R3.1)', function (): void {
    Storage::fake('public', ['url' => 'http://not-the-host.test/storage']);
    Storage::disk('public')->put('bsf/logos/saved.png', UploadedFile::fake()->image('saved.png')->getContent());

    config(['app.url' => 'http://not-the-host.test']);
    config(['filesystems.disks.public.url' => 'http://not-the-host.test/storage']);

    $logo = collect(Livewire::test(CreateBsfVerified::class)->instance()->getSchema('form')->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => $component instanceof FileUpload);

    // The component's own callback, as the form calls it for a stored file.
    $callback = (new ReflectionProperty($logo, 'getUploadedFileUsing'))->getValue($logo);
    $file = $callback($logo, 'bsf/logos/saved.png', 'saved.png');

    expect($file['url'])->toBe(asset('storage/bsf/logos/saved.png'))
        ->and($file['url'])->not->toContain('not-the-host.test');
});
