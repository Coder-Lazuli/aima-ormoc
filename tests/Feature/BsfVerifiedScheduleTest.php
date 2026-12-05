<?php

use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use Livewire\Livewire;
use Tests\Support\BsfVerifiedFixtures as F;

beforeEach(function (): void {
    F::actingAsAdmin($this);
});

it('defaults new work days to 24 hours and saves them without times', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $verified = BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail();
    $expectedDays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    expect($verified->work_days_and_hrs)->toBe(
        array_map(fn (string $day): array => ['day' => $day, 'is_24h' => true], $expectedDays),
    );
});

it('saves a windowed donation day without an is_24h key when the toggle is off', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form([
            'donation_days_and_hrs' => [
                ['day' => 'Monday', 'is_24h' => false, 'open' => '08:00:00', 'close' => '17:00:00'],
            ],
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $verified = BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail();
    expect($verified->donation_days_and_hrs)->toBe([
        ['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00'],
    ]);
});

it('rejects a close time equal to the open time on a windowed row', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form([
            'work_days_and_hrs' => [
                ['day' => 'Monday', 'is_24h' => false, 'open' => '08:00:00', 'close' => '08:00:00'],
            ],
        ]))
        ->call('create')
        ->assertHasFormErrors(['work_days_and_hrs']);

    expect(BloodServiceFacility::count())->toBe(0);
});

it('allows an overnight window where close is before open', function (): void {

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form([
            'work_days_and_hrs' => [
                ['day' => 'Monday', 'is_24h' => false, 'open' => '09:00:00', 'close' => '02:00:00'],
            ],
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $verified = BsfVerified::where('display_name', 'Ormoc City Blood Bank')->firstOrFail();
    expect($verified->work_days_and_hrs)->toBe([
        ['day' => 'Monday', 'open' => '09:00:00', 'close' => '02:00:00'],
    ]);
});

it('keeps legacy windowed rows unchanged when editing (no silent 24h flip)', function (): void {
    $verified = F::record('Edit Schedule Facility', ['work_days_and_hrs' => F::window()]);

    Livewire::test(EditBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->fillForm(F::form([
            'full_name' => 'Edit Schedule Facility',
            'work_days_and_hrs' => F::window(),
        ]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($verified->fresh()->work_days_and_hrs)->toBe([
        ['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00'],
    ]);
});
