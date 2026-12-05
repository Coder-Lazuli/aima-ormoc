<?php

namespace App\Filament\Facility\Resources\BloodRequests\RelationManagers;

use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchRequestRules;
use App\Support\BloodDropIcon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R4.2.10 (drafted, B156): the batches made for a request, as a tab of its page, so staff see them where the request is.
 *
 * On this facility's own request they are the batches other facilities set aside for it (Inbound batches); on another
 * facility's request they are this facility's own for it (Our batches). Either way a facility sees a batch only as its sender
 * or its receiver, as the batch lists do: on another facility's request that is never another sender's batch (R7.4).
 * A row opens the batch's page of its own side, where it is received, turned down, managed or handed to the courier; another
 * facility's request has Create batch here, as its page has no such button of its own.
 */
class RequestBatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'batches';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return self::isOwn($ownerRecord) ? 'Inbound batches' : 'Our batches';
    }

    /** The page that holds it has already checked the viewer may open the request. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return true;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) self::mine($ownerRecord->batches()->getQuery())->count();
    }

    /** The tab has a header action of its own (Create batch), so it is not the read-only kind a request's page would give it. */
    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => self::mine($query)
                ->with(['sender'])
                ->withUnitsCount(BatchResource::verifiedId())
                ->withWaitingCount())
            ->columns([
                TextColumn::make('reference')
                    ->label('Batch')
                    ->state(fn (BloodBatch $record): string => $record->reference())
                    ->tooltip(fn (BloodBatch $record): string => (string) $record->getKey())
                    ->weight('semibold'),
                // Another facility's request has only this facility's own batches, so only an own request needs the sender said.
                TextColumn::make('from')
                    ->label('From')
                    ->state(fn (BloodBatch $record): ?string => $record->sender?->display_name)
                    ->visible(fn (): bool => self::isOwn($this->getOwnerRecord())),
                TextColumn::make('state')
                    ->label('Status')
                    ->state(fn (BloodBatch $record): string => $record->stateLabel(forSender: BatchResource::isOutbound($record)))
                    ->badge()
                    ->color(fn (BloodBatch $record): string => ($record->stage() ?? $record->status)->getColor())
                    ->icon(fn (BloodBatch $record) => ($record->stage() ?? $record->status)->getIcon()),
                TextColumn::make('units_count')->label('Units')->numeric(),
                TextColumn::make('updated_at')->label('Updated')->dateTime('M j, Y g:i A'),
            ])
            // What waits on someone first: open batches, then those with the courier, then the rest, newest first in each.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("CASE blood_batches.status WHEN 'OPEN' THEN 0 WHEN 'IN_TRANSIT' THEN 1 ELSE 2 END")
                ->orderByDesc('blood_batches.updated_at'))
            ->recordUrl(fn (BloodBatch $record): string => self::pageOf($record))
            ->headerActions([
                $this->createBatchAction(),
            ])
            ->paginated([10, 25, 50])
            ->columnManager(false)
            ->emptyStateIcon(Heroicon::OutlinedCube)
            ->emptyStateHeading(fn (): string => self::isOwn($this->getOwnerRecord()) ? 'No batch for this request yet' : 'You have no batch for this request')
            ->emptyStateDescription(fn (): string => self::isOwn($this->getOwnerRecord())
                ? 'Batches other facilities set aside for this request will appear here.'
                : 'Create a batch to send units for this request.');
    }

    /** Create batch on another facility's request: disabled, with the reason, while the request cannot take units (B92). */
    private function createBatchAction(): Action
    {
        return Action::make('createBatch')
            ->label('Create batch')
            ->icon(BloodDropIcon::outline())
            ->visible(fn (): bool => ! self::isOwn($this->getOwnerRecord()) && $this->getOwnerRecord()->from_unverified_bsf_id === null)
            ->disabled(fn (): bool => $this->createBlock() !== null)
            ->tooltip(fn (): ?string => $this->createBlock())
            ->url(fn (): string => BatchResource::getUrl('create', ['request' => $this->getOwnerRecord()->getKey()]));
    }

    private function createBlock(): ?string
    {
        $staff = self::staff();

        return $staff === null ? 'No facility account is signed in.' : app(BatchRequestRules::class)->requestRefusal($this->getOwnerRecord(), $staff);
    }

    /** The batch's page on the viewer's side of it: the sender's, or the receiver's. */
    private static function pageOf(BloodBatch $batch): string
    {
        return BatchResource::isOutbound($batch)
            ? OutboundBatchResource::getUrl('view', ['record' => $batch])
            : InboundBatchResource::getUrl('view', ['record' => $batch]);
    }

    /** Only the batches this facility sends or receives, as the batch lists: fails closed with no facility. */
    private static function mine(Builder $query): Builder
    {
        return $query->where(fn (Builder $batches): Builder => $batches
            ->from(BatchResource::verifiedId())
            ->orWhere(fn (Builder $received): Builder => $received->to(BatchResource::facilityId())));
    }

    private static function isOwn(Model $request): bool
    {
        $staff = self::staff();

        return $request instanceof BloodRequest
            && $staff !== null
            && (int) $request->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    private static function staff(): ?BsfStaffAccount
    {
        return Filament::auth()->user()?->bsfStaffAccount;
    }
}
