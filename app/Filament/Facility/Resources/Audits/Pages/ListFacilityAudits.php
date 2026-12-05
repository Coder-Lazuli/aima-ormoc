<?php

namespace App\Filament\Facility\Resources\Audits\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\Audits\FacilityAuditResource;
use Filament\Resources\Pages\ListRecords;

class ListFacilityAudits extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = FacilityAuditResource::class;
}
