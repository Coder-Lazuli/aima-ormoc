<?php

namespace App\Filament\Donor\Widgets;

class DonorHomeStats extends DonorDonationSummary
{
    protected string $view = 'filament.donor.partials.home-stats';

    protected ?string $emptyStateHeading = 'No donations yet';

    protected bool $hideDetailsWithoutDonations = true;

    protected bool $showNextDonation = false;
}
