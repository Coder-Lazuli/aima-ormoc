<?php

namespace App\Filament\Facility\Resources\TransferredUnits;

use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager;
use App\Filament\Facility\Resources\TransferredUnits\Pages\ViewTransferredUnit;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R7.4: the page behind a row of the Transferred tab, for a unit this facility has handed over. It
 * shows the unit as the facility held it when it let it go and the facility's own timeline entries,
 * and nothing else: not the unit's live state, nor where it went, nor whether it has come back.
 *
 * Not in the sidebar; a row of the Our Units page opens it. Read-only, with no list of its own.
 */
class TransferredUnitResource extends Resource
{
    protected static ?string $model = BloodUnitCustodySnapshot::class;

    /** Snapshots belong to a facility by `bsf_verified_id`, scoped explicitly below. */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'transferred-units';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'transferred unit';

    protected static ?string $recordTitleAttribute = 'blood_id';

    public static function getEloquentQuery(): Builder
    {
        // Fails closed: with no facility there is nothing to show.
        return parent::getEloquentQuery()->where('blood_unit_custody_snapshots.bsf_verified_id', Filament::getTenant()?->getKey() ?? 0);
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', BloodUnit::class) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny()
            && (int) $record->bsf_verified_id === (int) Filament::getTenant()?->getKey();
    }

    public static function getRelations(): array
    {
        return [
            TimelineRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'view' => ViewTransferredUnit::route('/{record}'),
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
