<?php

namespace App\Filament\Facility\Widgets;

use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptTabs;
use App\Filament\Facility\Widgets\Concerns\ReadsFacilityLists;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;

class DonationsWidget extends FacilitySummaryWidget
{
    use ReadsFacilityLists;

    protected ?string $heading = 'Donation attempts';

    protected ?string $headingDescription = 'Current queue and month-to-date outcomes.';

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        $now = now('Asia/Manila');
        $from = $now->copy()->startOfMonth()->toDateTimeString();
        $until = $now->toDateTimeString();
        $details = [Detail::make('In progress now', $this->donationsIn('in_progress'))
            ->url(DonationAttemptResource::getUrl('index', ['tab' => 'in_progress']))];

        foreach (['donated' => 'Donated this month', 'deferred' => 'Deferred this month', 'cancelled' => 'Cancelled this month'] as $tab => $label) {
            $count = DonationAttemptTabs::forFacility()[$tab]
                ->modifyQuery(DonationAttemptResource::getEloquentQuery())
                ->whereBetween('ended_at', [$from, $until])->count();

            $details[] = Detail::make($label, $count)
                ->url(DonationAttemptResource::getUrl('index', ['tab' => $tab, 'filters' => ['ended_at' => ['from' => $from, 'until' => $until]]]));
        }

        return $details;
    }

    protected function listUrl(): string
    {
        return DonationAttemptResource::getUrl('index');
    }

    public static function canView(): bool
    {
        return DonationAttemptResource::canViewAny();
    }
}
