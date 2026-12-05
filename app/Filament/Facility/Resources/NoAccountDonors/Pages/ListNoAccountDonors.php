<?php

namespace App\Filament\Facility\Resources\NoAccountDonors\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\NoAccountDonors\NoAccountDonorResource;
use Filament\Resources\Pages\ListRecords;

class ListNoAccountDonors extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = NoAccountDonorResource::class;

    protected static ?string $title = 'No account';

    protected ?string $subheading = 'Donors recorded at a blood bank who do not have a user account yet. Open one to register an account for them.';

    /** The list is read-only; registering an account is done from the donor's page. */
    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return 'No account';
    }
}
