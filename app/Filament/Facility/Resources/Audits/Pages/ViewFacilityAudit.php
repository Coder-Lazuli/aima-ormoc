<?php

namespace App\Filament\Facility\Resources\Audits\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\Audits\FacilityAuditResource;
use App\Filament\Resources\Audit\AuditInfolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewFacilityAudit extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = FacilityAuditResource::class;

    public function getSubheading(): Htmlable
    {
        return AuditInfolist::subheading($this->getRecord());
    }
}
