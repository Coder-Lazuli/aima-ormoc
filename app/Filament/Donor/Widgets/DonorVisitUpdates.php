<?php

namespace App\Filament\Donor\Widgets;

use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use Filament\Facades\Filament;
use LaBoiteACode\FilamentDashboardWidgets\Data\TimelineEvent;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\TimelineWidget;

class DonorVisitUpdates extends TimelineWidget
{
    protected static bool $isLazy = false;

    protected ?string $emptyStateHeading = 'No updates yet. Staff record each step here.';

    public static function canView(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'donor' && Filament::auth()->check();
    }

    /** @return list<TimelineEvent> */
    protected function getEvents(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $visit = app(DonorSelfServiceRead::class)->currentVisit($user);

        return array_map(
            fn (array $entry): TimelineEvent => TimelineEvent::make($entry['description'])
                ->color('success')
                ->description($entry['occured_at']),
            $visit['timeline'] ?? [],
        );
    }
}
