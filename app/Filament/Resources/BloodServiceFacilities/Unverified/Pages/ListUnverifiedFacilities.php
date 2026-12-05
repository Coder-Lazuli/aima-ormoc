<?php

namespace App\Filament\Resources\BloodServiceFacilities\Unverified\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\Audit\AuditTrailAction;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;

class ListUnverifiedFacilities extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = UnverifiedFacilityResource::class;

    public function table(Table $table): Table
    {
        return UnverifiedFacilityResource::table($table)
            ->recordActions([
                EditAction::make()->label('Correct name'),
                AuditTrailAction::forFacility(),
            ]);
    }
}
