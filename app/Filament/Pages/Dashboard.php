<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AuditComplianceStatsWidget;
use App\Filament\Widgets\BloodServiceFacilitiesStatsWidget;
use App\Filament\Widgets\FacilityStatusWidget;
use App\Filament\Widgets\NeedsAttentionWidget;
use App\Filament\Widgets\RecentAuditEventsTable;
use App\Filament\Widgets\UsersStatsWidget;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;

class Dashboard extends BaseDashboard
{
    // The four tiles of an overview board, not the house of a front page: this is a grid of cards, and Reports has the bar chart.
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    public function getColumns(): int|array
    {
        return [
            'default' => 1,
            'lg' => 2,
        ];
    }

    public function getWidgetsContentComponent(): Component
    {
        return Grid::make(1)
            ->schema([
                Section::make('Needs attention')
                    ->id('needs-attention')
                    ->contained(false)
                    ->schema(fn (): array => [
                        Grid::make($this->getColumns())
                            ->schema(fn (): array => $this->getWidgetsSchemaComponents([
                                NeedsAttentionWidget::class,
                            ])),
                    ]),
                Section::make('Users, facilities and audit')
                    ->id('registry-audit')
                    ->contained(false)
                    ->schema(fn (): array => [
                        Grid::make($this->getColumns())
                            ->schema(fn (): array => $this->getWidgetsSchemaComponents([
                                UsersStatsWidget::class,
                                BloodServiceFacilitiesStatsWidget::class,
                                FacilityStatusWidget::class,
                                AuditComplianceStatsWidget::class,
                                RecentAuditEventsTable::class,
                            ])),
                    ]),
            ]);
    }
}
