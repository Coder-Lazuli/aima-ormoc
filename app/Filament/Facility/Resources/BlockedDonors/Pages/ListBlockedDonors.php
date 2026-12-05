<?php

namespace App\Filament\Facility\Resources\BlockedDonors\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BlockedDonors\BlockedDonorResource;
use Filament\Resources\Pages\ListRecords;

class ListBlockedDonors extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BlockedDonorResource::class;

    protected static ?string $title = 'Blocked';

    protected ?string $subheading = 'Donors whose profile is blocked: they withdrew consent to processing. Open one to identify them, or unblock them when they consent again.';

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return 'Blocked';
    }
}
