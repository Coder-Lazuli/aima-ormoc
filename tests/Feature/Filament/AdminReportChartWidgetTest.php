<?php

use App\Filament\Widgets\AdminReportChartWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

beforeEach(function (): void {
    T::seedReferenceData();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->withAppAdmin()->create());
});

it('plots each account state without including totals as a series or counting people', function (): void {
    $chart = Livewire::test(AdminReportChartWidget::class, [
        'chartHeading' => 'Current accounts by access and state',
        'chartDescription' => 'As of now. Counts role accounts, not unique people.',
        'stacked' => true,
        'table' => [
            'columns' => ['Access', 'Active', 'Deactivated', 'Suspended', 'Total'],
            'rows' => [['Donor accounts', 7, 2, 0, 9], ['App administrators', 1, 0, 1, 2]],
            'totals' => ['Total', 8, 2, 1, 11],
        ],
    ])->assertOk()->assertSee('As of now. Counts role accounts, not unique people.')
        ->assertSee('fi-wi-chart', false)->assertDontSee('wire:poll', false);

    $data = $chart->instance()->getData();

    expect($data['labels'])->toBe(['Donor accounts', 'App administrators'])
        ->and(array_column($data['datasets'], 'label'))->toBe(['Active', 'Deactivated', 'Suspended'])
        ->and(array_column($data['datasets'], 'data'))->toBe([[7, 1], [2, 0], [0, 1]]);
});

it('preserves zero event periods in a populated audit timeline', function (): void {
    $chart = Livewire::test(AdminReportChartWidget::class, [
        'chartType' => 'line',
        'table' => ['columns' => ['Day', 'Events'], 'rows' => [['Nov 1, 2026', 4], ['Nov 2, 2026', 0], ['Nov 3, 2026', 2]]],
    ])->assertOk();

    expect($chart->instance()->getData()['datasets'][0]['data'])->toBe([4, 0, 2])
        ->and($chart->instance()->isEmpty())->toBeFalse();
});

it('plots facility statuses with the same counts as the registry table', function (): void {
    $chart = Livewire::test(AdminReportChartWidget::class, [
        'stacked' => true,
        'table' => [
            'columns' => ['Kind', 'Active', 'Suspended', 'Decommissioned', 'Total'],
            'rows' => [['Blood bank', 1, 0, 0, 1], ['Blood station', 2, 1, 1, 4]],
        ],
    ])->assertOk();

    $data = $chart->instance()->getData();

    expect($data['labels'])->toBe(['Blood bank', 'Blood station'])
        ->and(array_column($data['datasets'], 'label'))->toBe(['Active', 'Suspended', 'Decommissioned'])
        ->and(array_column($data['datasets'], 'data'))->toBe([[1, 2], [0, 1], [0, 1]]);
});

it('prevents the browser from replacing the server supplied report figures', function (): void {
    $chart = Livewire::test(AdminReportChartWidget::class);

    expect(fn () => $chart->set('table.rows', [['Forged category', 999]]))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('shows a native empty state when there are no positive counts', function (array $rows): void {
    Livewire::test(AdminReportChartWidget::class, [
        'table' => ['columns' => ['Category', 'Events'], 'rows' => $rows],
    ])->assertOk()->assertSee('No counts to chart')->assertSee('Exact figures are in the Table tab.');
})->with(['no rows' => [[]], 'zero counts' => [[['Security', 0], ['Account', 0]]]]);

it('denies direct chart requests from guests and inactive or non-admin users', function (string $access): void {
    if ($access === 'guest') {
        auth()->logout();
    } else {
        $this->actingAs($access === 'suspended'
            ? User::factory()->withAppAdmin(suspended: true)->create()
            : User::factory()->create());
    }

    Livewire::test(AdminReportChartWidget::class)->assertForbidden();
})->with(['guest', 'suspended', 'non-admin']);

it('refuses chart updates after administrator access is suspended', function (): void {
    $chart = Livewire::test(AdminReportChartWidget::class)->assertOk();
    auth()->user()->appAdminAccount()->update(['suspended' => true]);
    $this->actingAs(auth()->user()->fresh());

    $chart->call('updateChartData')->assertForbidden();
});
