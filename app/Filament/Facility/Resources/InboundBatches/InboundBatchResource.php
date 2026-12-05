<?php

namespace App\Filament\Facility\Resources\InboundBatches;

use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\BatchListTable;
use App\Filament\Facility\Resources\Batches\RelationManagers\BatchHistoryRelationManager;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\InboundBatches\Pages\ListInboundBatches;
use App\Filament\Facility\Resources\InboundBatches\Pages\ReceiveBatchUnits;
use App\Filament\Facility\Resources\InboundBatches\Pages\TurnDownBatchUnits;
use App\Filament\Facility\Resources\InboundBatches\Pages\ViewInboundBatch;
use App\Filament\Facility\Resources\InboundBatches\RelationManagers\InboundBatchUnitsRelationManager;
use App\Filament\Facility\Resources\IncomingUnits\IncomingUnitResource;
use App\Filament\FacilityMark;
use App\Filament\Infolist\Components\BatchProgressionEntry;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Support\ShortCode;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * R4.2.10 (drafted, B149), slice 1b: the batches set aside for this facility's stock or on their way to it, as the receiving
 * facility may see them (R7.4). The units are still the sender's, so a batch shows only what the restricted unit page shows
 * and its own events with no names or notes; the receiving facility takes the units in by scanning them (Receive units), or
 * turns them down before a courier has them. It has its own sidebar item and list (B164).
 */
class InboundBatchResource extends Resource
{
    protected static ?string $model = BloodBatch::class;

    /** Scoped to the receiver below: a batch is not owned by the facility it is for. */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'inbound-batches';

    protected static ?string $navigationLabel = 'Inbound batches';

    protected static UnitEnum|string|null $navigationGroup = 'Blood Units';

    protected static ?int $navigationSort = 2;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static ?string $modelLabel = 'batch';

    protected static ?string $pluralModelLabel = 'inbound batches';

    public static function getEloquentQuery(): Builder
    {
        // Fails closed: with no facility there is nothing to show.
        return parent::getEloquentQuery()
            ->to(self::facilityId())
            ->with(['sender'])
            ->withUnitsCount((int) (Filament::getTenant()?->getKey() ?? 0))
            ->withWaitingCount();
    }

    private static function facilityId(): int
    {
        return (int) (Filament::getTenant()?->bsf_id ?? 0);
    }

    /** The mark on the sidebar item: what is waiting on this facility. */
    public static function getNavigationBadge(): ?string
    {
        $count = self::awaitingCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /** The batch's page and the pages that receive or turn down its units (and the unit's own incoming page) are lit on this item. */
    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return ['filament.facility.resources.inbound-batches.*', 'filament.facility.resources.incoming-units.*'];
    }

    /** The trail above a receiver's page, which sits outside the list: the group, then this list. */
    public static function crumbs(): array
    {
        return ['Blood Units', self::getUrl('index') => 'Inbound batches'];
    }

    /** The statuses a tab of the list shows. */
    public static function statusesOf(string $tab): array
    {
        return match ($tab) {
            'coming' => [BloodBatchStatus::Open, BloodBatchStatus::InTransit],
            'closed' => [BloodBatchStatus::Closed, BloodBatchStatus::Cancelled],
            default => BloodBatchStatus::cases(),
        };
    }

    public static function table(Table $table): Table
    {
        return BatchListTable::configure($table, outbound: false);
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', BloodUnit::class) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny() && (int) $record->destination_bsf_id === self::facilityId();
    }

    /** Batches for this facility that a courier has or that may still be turned down: the sidebar mark and the dashboard card. */
    public static function awaitingCount(): int
    {
        return BloodBatch::query()->to(self::facilityId())->whereIn('status', [BloodBatchStatus::Open->value, BloodBatchStatus::InTransit->value])->count();
    }

    /**
     * The batch's page for the receiver, laid out as the sender's: the summary and the record are the Overview, and the units
     * still to come (with what the restricted unit page shows of each) and the batch's own events, without names or notes,
     * are tabs beside it.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            // R4.2.12: where the batch stands between the facility that sends it and this one, as the receiver may read it.
            Section::make('Progression')
                ->description('Follow this batch from its sender to its receipt.')
                ->hiddenLabel()
                ->schema([
                    BatchProgressionEntry::make('batch_progression')
                        ->forSender(false)
                        ->hiddenLabel()
                        ->columnSpanFull(),
                ]),
            Section::make('Batch Summary')
                ->description('Review where the batch comes from and how ready it is.')
                ->schema([
                    TextEntry::make('state')
                        ->label('Status')
                        ->state(fn (BloodBatch $record): string => $record->stateLabel())
                        ->badge()
                        ->color(fn (BloodBatch $record): string => ($record->stage() ?? $record->status)->getColor())
                        ->icon(fn (BloodBatch $record) => ($record->stage() ?? $record->status)->getIcon())
                        ->helperText(fn (BloodBatch $record): ?string => $record->progressLine()),
                    TextEntry::make('sender.display_name')->label('From')->formatStateUsing(FacilityMark::cell('sender')),
                    TextEntry::make('request_reference')
                        ->label('For your request')
                        ->state(fn (BloodBatch $record): ?string => $record->request_id === null ? null : ShortCode::of((string) $record->request_id))
                        ->url(fn (BloodBatch $record): ?string => $record->request_id === null ? null : BloodRequestResource::getUrl('view', ['record' => $record->request_id]))
                        ->color('primary')
                        ->visible(fn (BloodBatch $record): bool => $record->request_id !== null),
                    TextEntry::make('units_total')->label('Units still to come')->state(fn (BloodBatch $record): int => $record->units()->count()),
                    TextEntry::make('id')
                        ->label('Reference')
                        ->fontFamily(FontFamily::Mono)
                        ->icon(Heroicon::ClipboardDocument)
                        ->copyable()
                        ->copyMessage('Copied'),
                ])
                ->columns(2),
            // R7.4: the times only. The sending facility's staff are not named to the receiver.
            Section::make('Handover and record')
                ->description('Review when the batch was made and when it left the sending facility.')
                ->schema([
                    TextEntry::make('created_at')->label('Made')->dateTime('M j, Y g:i A'),
                    TextEntry::make('dispatched_at')->label('Handed to a courier')->dateTime('M j, Y g:i A')->placeholder('Not yet'),
                    TextEntry::make('updated_at')->label('Updated')->dateTime('M j, Y g:i A'),
                ])
                ->columns(2),
        ])->columns(1);
    }

    public static function getRelations(): array
    {
        return [
            InboundBatchUnitsRelationManager::class,
            BatchHistoryRelationManager::class,
        ];
    }

    /**
     * Where a unit of the batch is, as the receiver may read it (R7.4): received (it is out of the batch, and this facility's
     * own), with a courier, still in screening, or ready for pickup.
     */
    public static function unitStage(BloodUnit $unit, BloodBatch $batch): string
    {
        return match (true) {
            (string) $unit->batch_id !== (string) $batch->getKey() => 'Received',
            $unit->status === BloodUnitStatus::InTransit => 'In transit',
            $unit->status === BloodUnitStatus::Quarantined => 'Still in screening',
            default => 'Ready for pickup',
        };
    }

    /**
     * The page of a unit: its own page once it is received, the restricted incoming page when it is ready or with a courier, and
     * none for one still in screening (R7.4).
     */
    public static function unitUrl(BloodUnit $unit, BloodBatch $batch): ?string
    {
        if ((string) $unit->batch_id !== (string) $batch->getKey()) {
            return BloodUnitResource::getUrl('view', ['record' => $unit]);
        }

        return $unit->isOfferedTo((int) $batch->destination_bsf_id) || $unit->status === BloodUnitStatus::InTransit
            ? IncomingUnitResource::getUrl('view', ['record' => $unit])
            : null;
    }

    /**
     * The units the Units tab lists: the ones still in the batch, and the ones this facility received from it. A receipt is the
     * unit's "stored" entry written with the batch, by this facility; the same entry written by the sender is a return.
     *
     * @return Builder<BloodUnit>
     */
    public static function listedUnits(BloodBatch $batch, int $receiverVerifiedId): Builder
    {
        $received = BloodUnitTimeline::query()
            ->where('batch_id', $batch->getKey())
            ->where('action', BloodUnitAction::Stored->value)
            ->where('bsf_verified_id_at_time', $receiverVerifiedId)
            ->select('blood_id');

        return BloodUnit::query()->where(fn (Builder $units): Builder => $units
            ->where('batch_id', $batch->getKey())
            ->orWhereIn('serial_number', $received));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInboundBatches::route('/'),
            'view' => ViewInboundBatch::route('/{record}'),
            'receive' => ReceiveBatchUnits::route('/{record}/receive'),
            'turn-down' => TurnDownBatchUnits::route('/{record}/turn-down'),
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

    public static function canGloballySearch(): bool
    {
        return false;
    }
}
