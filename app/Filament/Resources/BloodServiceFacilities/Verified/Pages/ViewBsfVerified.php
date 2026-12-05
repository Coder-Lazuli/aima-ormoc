<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\Audit\AuditTrailAction;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedActions;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * A page, not the table's modal, so the facility's public contacts (R3.7) sit beside its details. It is read through the
 * resource's infolist (BsfVerifiedInfolist), not the edit form.
 */
class ViewBsfVerified extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfVerifiedResource::class;

    protected function getHeaderActions(): array
    {
        // A row only opens this page now, so Edit and the rest of what the rows held are here: Edit as the button,
        // the rest in the menu.
        return [
            EditAction::make(),
            ActionGroup::make([AuditTrailAction::forFacility(), ...BsfVerifiedActions::all()])
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->iconButton()
                ->color('gray')
                ->tooltip('More actions'),
        ];
    }
}
