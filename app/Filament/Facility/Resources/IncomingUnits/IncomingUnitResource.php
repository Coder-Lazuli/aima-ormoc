<?php

namespace App\Filament\Facility\Resources\IncomingUnits;

use App\Filament\Facility\Resources\IncomingUnits\Pages\ViewIncomingUnit;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R4.2.7, R7.4: the page behind a row of the Inbound tab, for a unit set aside for this facility or on its way to it.
 * The unit is still the sender's to account for, so its own page stays closed; this shows the receiver what it needs
 * to decide whether to take it (the unit itself and its screening result, but not the donor, the sender's history or
 * anything about the request) and carries Reject and Confirm receipt.
 *
 * Not in the sidebar; a row of the Our Units page opens it. Read-only, with no list of its own.
 */
class IncomingUnitResource extends Resource
{
    protected static ?string $model = BloodUnit::class;

    /** Scoped explicitly below: an inbound unit is not owned by the receiving facility. */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'incoming-units';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'incoming unit';

    protected static ?string $recordTitleAttribute = 'serial_number';

    public static function getEloquentQuery(): Builder
    {
        // Fails closed: with no facility there is nothing to show.
        return parent::getEloquentQuery()->inboundTo((int) (Filament::getTenant()?->bsf_id ?? 0));
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', BloodUnit::class) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny()
            && BloodUnit::query()->inboundTo((int) (Filament::getTenant()?->bsf_id ?? 0))->whereKey($record->getKey())->exists();
    }

    public static function getPages(): array
    {
        return [
            'view' => ViewIncomingUnit::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }
}
