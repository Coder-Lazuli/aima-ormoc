<?php

namespace App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages;

use App\Enums\BsfStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedActions;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BsfVerified;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * R3.1: where a facility's decommission stands, in words: what is being done while it is under way, why it stopped, or
 * what it settled. Reinstating takes the facility back to the verified list, so its page goes there.
 */
class ViewBsfDecommissioned extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfDecommissionedResource::class;

    protected function getHeaderActions(): array
    {
        $actions = array_map(fn ($action) => match ($action->getName()) {
            'reinstate' => $action->after(function (BsfVerified $record): void {
                if ($record->fresh()?->status === BsfStatus::Active) {
                    $this->redirect(BsfVerifiedResource::getUrl('view', ['record' => $record]));
                }
            }),
            'resume' => $action->after(fn (BsfVerified $record) => $record->refresh()),
            default => $action,
        }, BsfDecommissionedActions::all());

        return [
            ActionGroup::make($actions)
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->iconButton()
                ->color('gray')
                ->tooltip('More actions'),
        ];
    }
}
