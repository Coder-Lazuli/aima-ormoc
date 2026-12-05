<?php

namespace App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use Filament\Resources\Pages\ListRecords;

class ListBsfDecommissioned extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfDecommissionedResource::class;
}
