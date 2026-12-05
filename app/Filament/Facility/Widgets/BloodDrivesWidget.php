<?php

namespace App\Filament\Facility\Widgets;

use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Widgets\Concerns\ReadsFacilityLists;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;

class BloodDrivesWidget extends FacilitySummaryWidget
{
    use ReadsFacilityLists;

    protected ?string $heading = 'Blood drives';

    protected ?string $headingDescription = 'Hosted or accepted participation. An administrator must answer invitations.';

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        return [
            Detail::make('Ongoing', $this->drivesIn('ongoing', confirmed: true))->url($this->driveUrl('ongoing')),
            Detail::make('Upcoming', $this->drivesIn('upcoming', confirmed: true))->url($this->driveUrl('upcoming')),
            Detail::make('Pending invitations', $this->drivesIn('invitations'))
                ->url(BloodDriveResource::getUrl('index', ['tab' => 'invitations'])),
        ];
    }

    private function driveUrl(string $tab): string
    {
        return BloodDriveResource::getUrl('index', ['tab' => $tab, 'filters' => ['confirmed_participation' => ['isActive' => true]]]);
    }

    protected function listUrl(): string
    {
        return BloodDriveResource::getUrl('index');
    }

    public static function canView(): bool
    {
        return BloodDriveResource::canViewAny();
    }
}
