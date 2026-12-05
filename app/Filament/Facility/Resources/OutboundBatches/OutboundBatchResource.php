<?php

namespace App\Filament\Facility\Resources\OutboundBatches;

use App\Enums\BloodBatchStage;
use App\Enums\BloodBatchStatus;
use App\Filament\Facility\Resources\Batches\BatchListTable;
use App\Filament\Facility\Resources\Batches\RelationManagers\BatchHistoryRelationManager;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\OutboundBatches\Pages\ListOutboundBatches;
use App\Filament\Facility\Resources\OutboundBatches\Pages\ViewOutboundBatch;
use App\Filament\Facility\Resources\OutboundBatches\RelationManagers\BatchUnitsRelationManager;
use App\Filament\FacilityMark;
use App\Filament\Infolist\Components\BatchProgressionEntry;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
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
 * R4.2.10 (drafted, B149), slice 1a: the facility's outbound batches, the units it has set aside for another facility's stock
 * and hands to a courier together, with their own sidebar item and list (B164). A batch is the sender's alone to read and change.
 */
class OutboundBatchResource extends Resource
{
    protected static ?string $model = BloodBatch::class;

    /** Scoped to the sender below: a batch has no tenant column of its own to scope on. */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'outbound-batches';

    protected static ?string $navigationLabel = 'Outbound batches';

    protected static UnitEnum|string|null $navigationGroup = 'Blood Units';

    protected static ?int $navigationSort = 3;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?string $modelLabel = 'batch';

    protected static ?string $pluralModelLabel = 'outbound batches';

    public static function getEloquentQuery(): Builder
    {
        // Fails closed: with no facility there is nothing to show.
        return parent::getEloquentQuery()
            ->from((int) (Filament::getTenant()?->getKey() ?? 0))
            ->with(['destination.verified', 'request', 'createdBy.user', 'dispatchedBy.user'])
            ->withUnitsCount((int) (Filament::getTenant()?->getKey() ?? 0))
            ->withWaitingCount();
    }

    /** The batch's page and the pages that make or change one (Create batch, Manage units, Move units) are lit on this item. */
    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return ['filament.facility.resources.outbound-batches.*', 'filament.facility.resources.batches.*'];
    }

    /** The trail above a sender's page, which sits outside the list: the group, then this list. */
    public static function crumbs(): array
    {
        return ['Blood Units', self::getUrl('index') => 'Outbound batches'];
    }

    /** The statuses a tab of the list shows. */
    public static function statusesOf(string $tab): array
    {
        return match ($tab) {
            'open' => [BloodBatchStatus::Open],
            'in-transit' => [BloodBatchStatus::InTransit],
            'closed' => [BloodBatchStatus::Closed, BloodBatchStatus::Cancelled],
            default => BloodBatchStatus::cases(),
        };
    }

    public static function table(Table $table): Table
    {
        return BatchListTable::configure($table, outbound: true);
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', BloodUnit::class) ?? false;
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny() && (int) $record->from_verified_bsf_id === (int) (Filament::getTenant()?->getKey() ?? 0);
    }

    /**
     * The batch's page, laid out as a request's: the summary and the record are the Overview, and the units (where they are
     * released or moved) and the history are tabs beside it.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            // R4.2.12: where the batch stands between this facility and the one it is for.
            Section::make('Progression')
                ->description('Follow this batch from its making to its receipt.')
                ->hiddenLabel()
                ->schema([
                    BatchProgressionEntry::make('batch_progression')
                        ->forSender()
                        ->hiddenLabel()
                        ->columnSpanFull(),
                ]),
            Section::make('Batch Summary')
                ->description('Review where the batch is going and how ready it is.')
                ->schema([
                    TextEntry::make('state')
                        ->label('Status')
                        ->state(fn (BloodBatch $record): string => $record->stateLabel(forSender: true))
                        ->badge()
                        ->color(fn (BloodBatch $record): string => ($record->stage() ?? $record->status)->getColor())
                        ->icon(fn (BloodBatch $record) => ($record->stage() ?? $record->status)->getIcon())
                        ->helperText(fn (BloodBatch $record): ?string => $record->progressLine()),
                    TextEntry::make('destination.display_name')
                        ->label('For')
                        ->formatStateUsing(FacilityMark::cell('destination'))
                        ->helperText(fn (BloodBatch $record): ?string => $record->destination?->verified === null ? 'An unverified facility: its units leave the verified network with the courier.' : null),
                    TextEntry::make('request_reference')
                        ->label('Request')
                        ->state(fn (BloodBatch $record): ?string => $record->request_id === null ? null : ShortCode::of((string) $record->request_id))
                        ->url(fn (BloodBatch $record): ?string => $record->request_id === null ? null : BloodRequestResource::getUrl('view', ['record' => $record->request_id]))
                        ->color('primary')
                        ->visible(fn (BloodBatch $record): bool => $record->request_id !== null),
                    // R5.2: a paper request is this facility's own record of a patient at an outside facility: the sender sees it.
                    TextEntry::make('paper_patient')
                        ->label('Patient')
                        ->state(fn (BloodBatch $record): ?string => $record->request?->from_unverified_bsf_id === null
                            ? null
                            : (string) $record->request->patient_name
                                .($record->request->physician !== null ? ' · '.$record->request->physician : ''))
                        ->visible(fn (BloodBatch $record): bool => $record->request?->from_unverified_bsf_id !== null),
                    TextEntry::make('units_total')->label('Units')->state(fn (BloodBatch $record): int => $record->units()->count()),
                    TextEntry::make('id')
                        ->label('Reference')
                        ->fontFamily(FontFamily::Mono)
                        ->icon(Heroicon::ClipboardDocument)
                        ->copyable()
                        ->copyMessage('Copied'),
                ])
                ->columns(2),
            Section::make('Handover and record')
                ->description('Review who made the batch and when it left. Once a courier has it, it cannot be changed.')
                ->schema([
                    TextEntry::make('created_at')->label('Made')->dateTime('M j, Y g:i A'),
                    TextEntry::make('createdBy.user.name')->label('Made by'),
                    TextEntry::make('dispatched_at')->label('Handed to a courier')->dateTime('M j, Y g:i A')->placeholder('Not yet'),
                    TextEntry::make('dispatchedBy.user.name')->label('Handed over by')
                        ->visible(fn (BloodBatch $record): bool => $record->dispatched_at !== null),
                    TextEntry::make('updated_at')->label('Updated')->dateTime('M j, Y g:i A'),
                    TextEntry::make('updatedBy.user.name')->label('Updated by'),
                ])
                ->columns(2),
        ])->columns(1);
    }

    public static function getRelations(): array
    {
        return [
            BatchUnitsRelationManager::class,
            BatchHistoryRelationManager::class,
        ];
    }

    public static function stageOf(BloodBatch $batch): BloodBatchStage|BloodBatchStatus
    {
        return $batch->stage() ?? $batch->status;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutboundBatches::route('/'),
            'view' => ViewOutboundBatch::route('/{record}'),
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
