<?php

use App\Filament\Widgets\BloodServiceFacilitiesStatsWidget;
use App\Filament\Widgets\UsersStatsWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

it('breaks users down into totals, verified and unverified', function (): void {
    User::factory()->create(['status' => 'VERIFIED']);
    User::factory()->create(['status' => 'VERIFIED']);
    User::factory()->create(['status' => 'UNVERIFIED']);

    $method = new ReflectionMethod(UsersStatsWidget::class, 'getItems');
    $stats = $method->invoke(new UsersStatsWidget);

    expect(array_map(static fn ($stat): mixed => $stat->getValue(), $stats))
        ->toBe([2.0, 1.0]);
    expect((new UsersStatsWidget)->getHeading())->toBe('Total Users: 3');
});

it('describes the number of new users created this month', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 8, 12, 0, 0));

    try {
        User::factory()->create(['status' => 'UNVERIFIED']);
        User::factory()->create(['status' => 'UNVERIFIED', 'created_at' => now()->subMonths(1)]);

        expect((new UsersStatsWidget)->getHeadingDescription())->toBe('+1 user this September');
    } finally {
        Carbon::setTestNow();
    }
});

it('renders breakdowns with accessible header navigation', function (string $widget, string $heading, string $label, string $layout, string $browseLabel): void {
    $this->actingAs(User::factory()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test($widget)
        ->assertSee($heading)
        ->assertSee($label)
        ->assertSeeHtml($layout)
        ->assertSee('See more')
        ->assertSeeHtml('fi-link')
        ->assertSeeHtml('aria-label="'.$browseLabel.'"');
})->with([
    'users' => [UsersStatsWidget::class, 'Total Users', 'Verified', 'aria-label="Breakdown"', 'Browse users'],
    'facilities' => [BloodServiceFacilitiesStatsWidget::class, 'Verified BSF', 'Blood Banks', 'aria-label="Breakdown"', 'Browse facilities'],
]);

it('shows verification counts and percentages without counting the total as a segment', function (): void {
    $user = User::factory()->create(['status' => 'VERIFIED']);
    User::factory()->create(['status' => 'VERIFIED']);
    User::factory()->create(['status' => 'UNVERIFIED']);
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(UsersStatsWidget::class)
        ->assertSee('Total Users: 3')
        ->assertSeeHtml('--col-span-lg: 1 / -1;')
        ->assertSee('Verified')
        ->assertSee('Unverified')
        ->assertSee('66.7%')
        ->assertSee('33.3%')
        ->assertSeeHtml('<progress')
        ->assertDontSeeHtml('fi-fdw-segbar__track')
        ->assertDontSeeHtml('fi-fdw-details');
});

it('provides browse navigation without add user or quick actions', function (): void {
    $this->actingAs(User::factory()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(UsersStatsWidget::class)
        ->assertSeeHtml('aria-label="Browse users"')
        ->assertDontSee('Quick actions')
        ->assertDontSee('Add user');
});

it('shows an empty verification breakdown when there are no users', function (): void {
    $this->actingAs(User::factory()->make());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(UsersStatsWidget::class)
        ->assertSee('Total Users: 0')
        ->assertSee('Verified')
        ->assertSee('Unverified')
        ->assertSeeHtml('value="0"');
});

it('says there are no new users when the month is quiet', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 8, 12, 0, 0));

    try {
        $method = new ReflectionMethod(UsersStatsWidget::class, 'newAccountsThisMonthDescription');
        $description = $method->invoke(new UsersStatsWidget, 0, 'user');

        expect($description)->toBe('No new users this September');
    } finally {
        Carbon::setTestNow();
    }
});
