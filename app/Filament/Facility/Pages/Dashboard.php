<?php

namespace App\Filament\Facility\Pages;

use App\Filament\Facility\Widgets\BloodDrivesWidget;
use App\Filament\Facility\Widgets\DonationsWidget;
use App\Filament\Facility\Widgets\NeedsAttentionWidget;
use App\Filament\Facility\Widgets\RecentEventLogTable;
use App\Filament\Facility\Widgets\RequestsWidget;
use App\Filament\Facility\Widgets\ShortagesTable;
use App\Filament\Facility\Widgets\StockWidget;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;

/**
 * The facility's home: what needs attention, its stock, requests, donations and drives, and what happened lately.
 * Each widget decides for itself whether the viewer may see it (a blood station has no donations; only an
 * administrator reads the event log), so the page lists them all.
 */
class Dashboard extends BaseDashboard
{
    // The four tiles of an overview board, not the house of a front page: this is a grid of cards, and Reports has the bar chart.
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = 0;

    public function getColumns(): int|array
    {
        return [
            'default' => 1,
            'lg' => 2,
        ];
    }

    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [
            NeedsAttentionWidget::class,

            StockWidget::class,
            RequestsWidget::class,

            DonationsWidget::class,
            BloodDrivesWidget::class,

            ShortagesTable::class,

            RecentEventLogTable::class,
        ];
    }

    public function getWidgetsContentComponent(): Component
    {
        return Grid::make(1)->extraAttributes([
            'x-data' => '{ dashboardVisible: ! document.hidden }',
            'x-on:visibilitychange.document' => 'dashboardVisible = ! document.hidden',
            'x-show' => 'dashboardVisible',
        ])->schema([
            Section::make('Needs attention')
                ->contained(false)
                ->schema(fn (): array => $this->getWidgetsSchemaComponents([NeedsAttentionWidget::class])),
            Section::make('Facility overview')
                ->contained(false)
                ->schema([
                    Grid::make($this->getColumns())
                        ->schema(fn (): array => $this->getWidgetsSchemaComponents([
                            StockWidget::class, RequestsWidget::class, DonationsWidget::class, BloodDrivesWidget::class,
                            ShortagesTable::class, RecentEventLogTable::class,
                        ])),
                ]),
        ]);
    }
}
