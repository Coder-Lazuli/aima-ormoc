<?php

namespace App\Filament\Resources\Audit\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\Audit\AuditInfolist;
use App\Filament\Resources\Audit\AuditResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewAudit extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = AuditResource::class;

    public function getSubheading(): Htmlable
    {
        return AuditInfolist::subheading($this->getRecord());
    }
}
