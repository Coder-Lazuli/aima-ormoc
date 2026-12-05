<?php

namespace App\Filament\Facility\Resources\Donors\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\Donors\DonorResource;
use Filament\Resources\Pages\ListRecords;

class ListDonors extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = DonorResource::class;

    protected static ?string $title = 'Donor directory';

    protected ?string $subheading = 'Search and filter donors to contact them, across every facility in the network.';

    /**
     * The directory is for finding and contacting donors, so it has no add button.
     * A new donor is added by recording their donation attempt, from the Donations
     * list, so a donor never exists without one.
     */
    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return 'Donor directory';
    }
}
