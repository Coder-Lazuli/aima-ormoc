<?php

namespace App\Filament\Facility\Resources\Unverified\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListUnverifiedFacilities extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = FacilityUnverifiedResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
