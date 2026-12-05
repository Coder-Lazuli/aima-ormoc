<?php

namespace App\Filament\Donor\Widgets;

use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use Filament\Facades\Filament;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\DetailListWidget;

class DonorDonationSummary extends DetailListWidget
{
    protected ?string $heading = 'Donation summary';

    protected bool $hideDetailsWithoutDonations = false;

    /** The Overview shows what comes next; the home says only Eligible or Not Eligible (B110). */
    protected bool $showNextDonation = true;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'donor' && Filament::auth()->check();
    }

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        $stats = app(DonorSelfServiceRead::class)->stats($user);

        if ($this->hideDetailsWithoutDonations && $stats['total_donated'] === 0) {
            return [];
        }

        return [
            Detail::make('Total donations', $stats['total_donated']),
            Detail::make('First donation', $stats['first_donated_at'])->placeholder('No donations yet'),
            Detail::make('Last donation', $stats['last_donated_at'])->placeholder('No donations yet'),
            ...($this->showNextDonation ? [Detail::make('Next donation', DonorSelfServiceRead::nextDonation($stats))] : []),
        ];
    }
}
