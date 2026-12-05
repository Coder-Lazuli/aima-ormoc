<?php

namespace App\Filament\Facility\Widgets;

use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Widgets\Concerns\ReadsFacilityLists;
use App\Services\InventoryAvailability;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;

class StockWidget extends FacilitySummaryWidget
{
    use ReadsFacilityLists;

    protected ?string $heading = 'Stock';

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        return [
            Detail::make('Available', app(InventoryAvailability::class)->availableUnits($this->facility()->getKey())->count())
                ->url(BloodUnitResource::getUrl('index', ['tab' => 'stored', 'filters' => ['availability' => ['availability' => 'unreserved']]])),
            Detail::make('Reserved', $this->unitsQuery('all')->storedReserved()->count())
                ->url(BloodUnitResource::getUrl('index', ['tab' => 'all', 'filters' => ['availability' => ['availability' => 'reserved']]])),
            Detail::make('Quarantined and processing', $this->unitsIn('quarantined_processing'))
                ->url(BloodUnitResource::getUrl('index', ['tab' => 'quarantined_processing'])),
        ];
    }

    protected function listUrl(): string
    {
        return BloodUnitResource::getUrl('index');
    }

    public static function canView(): bool
    {
        return BloodUnitResource::canViewAny();
    }
}
