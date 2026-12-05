<?php

namespace App\Filament\Facility\Widgets;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Widgets\Concerns\ReadsFacilityLists;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;

/**
 * R5.1: this facility's open requests by where they stand, and how many published requests from other facilities still
 * need units (the ones this facility could help with).
 */
class RequestsWidget extends FacilitySummaryWidget
{
    use ReadsFacilityLists;

    protected static ?int $sort = 4;

    protected ?string $heading = 'Blood requests';

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        return [
            Detail::make('Our requests needing units', $this->requestsIn('needs_units'))
                ->url($this->requestsUrl('needs_units')),

            Detail::make('Our requests with units assigned', $this->requestsIn('units_assigned'))
                ->url($this->requestsUrl('units_assigned')),

            Detail::make('Our requests with units on site', $this->requestsIn('units_on_site'))
                ->url($this->requestsUrl('units_on_site')),

            Detail::make('Network requests needing units', $this->requestsIn('needs_units', network: true))
                ->url($this->requestsUrl('needs_units', network: true)),
        ];
    }

    public static function canView(): bool
    {
        return BloodRequestResource::canViewAny();
    }

    protected function listUrl(): string
    {
        return BloodRequestResource::getUrl('index');
    }
}
