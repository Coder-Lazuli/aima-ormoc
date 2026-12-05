<?php

namespace App\Filament\Resources\Audit;

use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Services\Access\GrantableAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;

/**
 * B87, R7.2: the "View audit trail" button on a facility's page (verified, decommissioned or unverified), which
 * opens the Audit log narrowed to that facility. For an app administrator only.
 */
class AuditTrailAction
{
    public static function forFacility(): Action
    {
        return Action::make('auditTrail')
            ->label('View audit trail')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->color('gray')
            ->visible(fn (BsfVerified|BsfUnverified $record): bool => app(GrantableAccess::class)->isActiveAppAdmin(Filament::auth()->user()))
            ->url(fn (BsfVerified|BsfUnverified $record): string => AuditResource::getUrl('index', ['filters' => ['facility' => ['bsf' => $record->bsf_id]]]));
    }
}
