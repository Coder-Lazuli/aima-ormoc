<?php

namespace App\Filament\Widgets;

use App\Filament\Facility\Pages\Reports;
use Livewire\Attributes\Locked;

/**
 * R7.8: the same chart the admin reports use, for a facility's own counts.
 */
class FacilityReportChartWidget extends AdminReportChartWidget
{
    #[Locked]
    public string $figuresNote = 'Exact figures are in the Table tab.';

    public function getDescription(): string
    {
        return $this->chartDescription.' '.__($this->figuresNote);
    }

    public function getEmptyStateDescription(): string
    {
        return __('All counts for this chart are zero.').' '.__($this->figuresNote);
    }

    public static function canView(): bool
    {
        return Reports::canAccess();
    }

    /** @return array{labels: list<string>, datasets: list<array<string, mixed>>} */
    public function getData(): array
    {
        $data = parent::getData();
        $colors = ['#2563eb', '#d97706', '#0d9488', '#9333ea'];

        foreach (array_keys($data['datasets']) as $index) {
            $data['datasets'][$index]['backgroundColor'] = $data['datasets'][$index]['borderColor'] = $colors[$index % count($colors)];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        $options = parent::getOptions();
        $options['plugins']['legend']['display'] = count($this->getCachedData()['datasets']) > 1;

        return $options;
    }
}
