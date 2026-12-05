<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBsfVerified extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfVerifiedResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
