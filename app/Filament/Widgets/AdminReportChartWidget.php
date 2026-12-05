<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Reports;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Locked;

class AdminReportChartWidget extends ChartWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '320px';

    /** @var array{columns?: list<string>, rows?: list<list<string|int>>, totals?: list<string|int>} */
    #[Locked]
    public array $table = [];

    #[Locked]
    public string $chartHeading = '';

    #[Locked]
    public string $chartDescription = '';

    #[Locked]
    public string $chartType = 'bar';

    #[Locked]
    public bool $stacked = false;

    public static function canView(): bool
    {
        return Reports::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canView(), 403);

        parent::mount();
    }

    public function getHeading(): string
    {
        return $this->chartHeading;
    }

    public function getDescription(): string
    {
        return $this->chartDescription.' '.__('Exact figures are in the Table tab.');
    }

    /** @return array{labels: list<string>, datasets: list<array<string, mixed>>} */
    public function getData(): array
    {
        abort_unless(static::canView(), 403);

        $columns = $this->table['columns'] ?? [];
        $rows = $this->table['rows'] ?? [];
        $series = array_slice($columns, 1, $this->stacked ? -1 : null, true);
        $datasets = [];

        foreach ($series as $column => $label) {
            $color = match ($label) {
                'Active' => '#16a34a',
                'Suspended' => '#d97706',
                'Deactivated', 'Decommissioned' => '#64748b',
                default => '#2563eb',
            };

            $datasets[] = [
                'label' => __($label),
                'data' => array_column($rows, $column),
                'backgroundColor' => $color,
                'borderColor' => $color,
                'borderWidth' => $this->chartType === 'line' ? 2 : 0,
                'fill' => false,
                'tension' => 0,
            ];
        }

        return [
            'labels' => array_map(fn (array $row): string => __((string) $row[0]), $rows),
            'datasets' => $datasets,
        ];
    }

    protected function getType(): string
    {
        return $this->chartType;
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        $isBar = $this->chartType === 'bar';

        return [
            'indexAxis' => $isBar ? 'y' : 'x',
            'maintainAspectRatio' => false,
            'scales' => [
                'x' => $isBar
                    ? ['beginAtZero' => true, 'stacked' => $this->stacked, 'ticks' => ['precision' => 0]]
                    : ['ticks' => ['maxTicksLimit' => 8]],
                'y' => $isBar
                    ? ['stacked' => $this->stacked, 'grid' => ['display' => false]]
                    : ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
            'plugins' => ['legend' => ['display' => $this->stacked, 'position' => 'bottom']],
        ];
    }

    public function isEmpty(): bool
    {
        foreach ($this->getCachedData()['datasets'] as $dataset) {
            if (array_sum($dataset['data']) > 0) {
                return false;
            }
        }

        return true;
    }

    public function getEmptyStateHeading(): string
    {
        return __('No counts to chart');
    }

    public function getEmptyStateDescription(): string
    {
        return __('All counts for this chart are zero. Exact figures are in the Table tab.');
    }
}
