<?php

namespace App\Filament\Facility\Resources\Batches;

use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Filament\Facility\Resources\Batches\Pages\ManageBatchUnits;
use App\Filament\Facility\Resources\Batches\Pages\MoveBatchUnits;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R4.2.10 (drafted, B164): the pages that make and change the batches a facility sends (Create batch, Manage units, Move units), and
 * what the batch resources share about the facility's side of a batch. It has no list and no sidebar item: the batches a facility
 * sends are listed in OutboundBatchResource and those coming to it in InboundBatchResource, each with its own item. A facility sees a
 * batch only as its sender or its receiver; the two never overlap, since a facility sends nothing to itself.
 */
class BatchResource extends Resource
{
    protected static ?string $model = BloodBatch::class;

    /** Scoped to the sender or the receiver below: a batch has no tenant column of its own to scope on. */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'batches';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'batch';

    protected static ?string $pluralModelLabel = 'batches';

    /** The batches this facility sends or that are for it. Fails closed: with no facility there is nothing to show. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where(fn (Builder $query): Builder => $query
                ->from(self::verifiedId())
                ->orWhere(fn (Builder $received): Builder => $received->to(self::facilityId())))
            ->with(['sender', 'destination.verified', 'request'])
            ->withUnitsCount(self::verifiedId())
            ->withWaitingCount();
    }

    /** The facility's `bsf_verified` id: the sender side of a batch. */
    public static function verifiedId(): int
    {
        return (int) (Filament::getTenant()?->getKey() ?? 0);
    }

    /** The facility's `blood_service_facilities` id: the receiving side of a batch. */
    public static function facilityId(): int
    {
        return (int) (Filament::getTenant()?->bsf_id ?? 0);
    }

    public static function isOutbound(BloodBatch $batch): bool
    {
        return (int) $batch->from_verified_bsf_id === self::verifiedId();
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', BloodUnit::class) ?? false;
    }

    public static function getPages(): array
    {
        return [
            'create' => CreateBatch::route('/create'),
            'manage' => ManageBatchUnits::route('/manage'),
            'move' => MoveBatchUnits::route('/move'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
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

    public static function canGloballySearch(): bool
    {
        return false;
    }
}
