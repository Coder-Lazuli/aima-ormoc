<?php

namespace App\Filament\Widgets;

use App\Filament\Facility\Pages\Reports as FacilityReports;
use App\Filament\Pages\Reports;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\DetailListWidget;
use Livewire\Attributes\Locked;

class ReportSummaryWidget extends DetailListWidget
{
    protected static bool $isLazy = false;

    /** @var list<array{label: string, value: int|string}> */
    #[Locked]
    public array $lines = [];

    public function mount(array $lines = [], ?string $heading = null): void
    {
        $this->lines = $lines;

        if (filled($heading)) {
            $this->heading($heading);
        }
    }

    public static function canView(): bool
    {
        return Reports::canAccess() || FacilityReports::canAccess();
    }

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        abort_unless(static::canView(), 403);

        return array_map(
            fn (array $line): Detail => Detail::make(__($line['label']), $line['value'])
                ->formatUsing(fn (int|string $value): string => is_int($value) ? number_format($value) : (string) $value),
            $this->lines,
        );
    }
}
