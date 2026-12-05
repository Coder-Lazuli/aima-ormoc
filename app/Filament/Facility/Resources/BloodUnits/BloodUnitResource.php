<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Filament\Facility\Resources\BloodUnits\Pages\CreateBloodUnit;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Filament\Facility\Resources\BloodUnits\Pages\RecordCrossmatch;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodUnit;
use App\Services\BloodUnits\BloodUnitAttention;
use App\Support\BloodDropIcon;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * R4.2.9's staff entry surface, and the unit record it produces.
 *
 * Deliberately minimal: a list, a read-only view, and the add-from-outside
 * form. R4.2.2-R4.2.5 and R4.2.7 exist as domain actions with no UI here yet,
 * which is the state they were already in - this resource does not widen that
 * scope, it only gives R4.2.9 somewhere to live.
 */
class BloodUnitResource extends Resource
{
    protected static ?string $model = BloodUnit::class;

    /**
     * A unit names its own custodian through keptBy — the same column
     * BloodUnitCustody reads, so the relationship is named rather than left to
     * Filament's default guess.
     *
     * Only meaningful while tenancy scoping is on; see $isScopedToTenant below.
     */
    protected static ?string $tenantOwnershipRelationshipName = 'keptBy';

    /**
     * R7.4-AC2/TAC3 — custody scoping is applied EXPLICITLY, in
     * getEloquentQuery() below, so Filament's tenancy global scope stays off.
     *
     * Leaving it on registered a scope on the BloodUnit *model* under one shared
     * per-panel name, and a model-wide scope rides on every BloodUnit::query()
     * in the panel — not just this resource's. Two legitimate cross-custody
     * paths paid for it: the Inbound tab listed zero rows, because an
     * inbound unit is still the SENDER's to account for, and
     * ReceiveTransferredUnitAction's own re-read threw ModelNotFoundException
     * for the same reason. This is the only resource in the panel that both
     * needs a tenant-owned relationship and must scope itself.
     */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'blood-units';

    protected static ?string $navigationLabel = 'Our Units';

    protected static UnitEnum|string|null $navigationGroup = 'Blood Units';

    protected static ?string $modelLabel = 'blood unit';

    protected static ?string $pluralModelLabel = 'blood units';

    // First in Blood Units: the facility's own units, ahead of incoming ones and the network's.
    protected static ?int $navigationSort = 1;

    /** A droplet: the icon set has none, so it is drawn (see BloodDropIcon). */
    public static function getNavigationIcon(): string|\BackedEnum|Htmlable|null
    {
        return BloodDropIcon::outline();
    }

    /** A mark while any unit needs this facility's attention (BloodUnitAttention). */
    public static function getNavigationBadge(): ?string
    {
        return app(BloodUnitAttention::class)->any(Filament::getTenant()) ? '!' : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', self::getModel()) ?? false;
    }

    public static function canCreate(): bool
    {
        return Filament::auth()->user()?->can('create', self::getModel()) ?? false;
    }

    public static function canAddFromOutside(): bool
    {
        return Filament::auth()->user()?->can('addFromOutside', self::getModel()) ?? false;
    }

    public static function table(Table $table): Table
    {
        return BloodUnitTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBloodUnits::route('/'),
            'create' => CreateBloodUnit::route('/create'),
            'crossmatch' => RecordCrossmatch::route('/crossmatch'),
            'view' => ViewBloodUnit::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'keptBy',
            'sourceBsf',
            'destinationBsf',
            'requestUnit',
        ]);

        // R7.4-AC2/TAC3 — custody scoping, stated explicitly rather than left
        // to Filament's tenancy global scope. That scope is registered per-model
        // under a single shared name when the panel boots, so which resource's
        // closure ends up attached to a given model depends on discovery order -
        // and a unit list is exactly the wrong place to leave that to chance.
        // The named scope fails closed on a null tenant, so an unresolved
        // tenant yields an empty list rather than an unfiltered one.
        $query->visibleTo(Filament::getTenant()?->getKey());

        return $query;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    /** The record's crumb: what staff call it, without changing the page's own heading. */
    public static function breadcrumbRecordTitle(Model $record): string
    {
        return $record->serial_number;
    }
}
