<?php

namespace App\Filament\Facility\Resources\OutboundBatches\RelationManagers;

use App\Enums\BloodBatchStatus;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BloodUnitTimeline;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Support\BloodDropIcon;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R4.2.10 (drafted, B149): the units of a batch, as the Units tab of its page: the ones still in it and, once it is handed over, every
 * unit handed over with it, so the tab keeps showing what the batch carried. A unit that has left is out of the batch: it is
 * Received (by the receiving facility, named), Returned to stock (this facility took it back with Not delivered) or Back in the
 * system (it came back through another facility). It shows only its blood type, component and expiry, which never change, and
 * opens its own page when it is this facility's again, or this facility's record of it from when it let it go (Transferred).
 *
 * The units still in the batch are changed with Manage units (take some out, add others) and moved with Move units, two buttons
 * in the table's header, on the row above the search box, each disabled, with the reason, once a courier has the batch (B92). The
 * page itself keeps only the print and the handover.
 */
class BatchUnitsRelationManager extends RelationManager
{
    protected static string $relationship = 'units';

    /** The units are changed here: take some out and add others, on the page of its own. */
    private function manageUnitsAction(): Action
    {
        return Action::make('manageUnits')
            ->label('Manage units')
            ->icon(BloodDropIcon::outline())
            ->color('gray')
            ->disabled(fn (): bool => $this->statusBlock() !== null)
            ->tooltip(fn (): ?string => $this->statusBlock())
            ->url(fn (): string => BatchResource::getUrl('manage', ['batch' => $this->getOwnerRecord()->getKey()]));
    }

    /** Units move to another open batch of this facility, or to a new one for any target: a wizard of its own. */
    private function moveUnitsAction(): Action
    {
        return Action::make('moveUnits')
            ->label('Move units')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->disabled(fn (): bool => $this->statusBlock() !== null)
            ->tooltip(fn (): ?string => $this->statusBlock())
            ->url(fn (): string => BatchResource::getUrl('move', ['batch' => $this->getOwnerRecord()->getKey()]));
    }

    /** Why the units cannot be changed now, or null when they can: the answer the server's refusal gives. */
    private function statusBlock(): ?string
    {
        return app(BatchMembership::class)->statusRefusal($this->getOwnerRecord()->status, [BloodBatchStatus::Open]);
    }

    protected static ?string $title = 'Units';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) self::listedUnits($ownerRecord)->count();
    }

    /**
     * The units the tab lists: the ones still in the batch, and the ones handed over with it (BloodBatch::handedOffUnits).
     *
     * @return Builder<BloodUnit>
     */
    public static function listedUnits(BloodBatch $batch): Builder
    {
        return BloodUnit::query()->where(fn (Builder $units): Builder => $units
            ->where('batch_id', $batch->getKey())
            ->orWhereIn('serial_number', BloodUnitTimeline::query()
                ->where('batch_id', $batch->getKey())
                ->where('action', BloodUnitAction::Transferred->value)
                ->select('blood_id')));
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->headerActions([
                $this->manageUnitsAction(),
                $this->moveUnitsAction(),
            ])
            ->query(fn (): Builder => self::listedUnits($this->batch()))
            // The units still in the batch first, then the received ones.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->orderByRaw('CASE WHEN batch_id = ? THEN 0 ELSE 1 END', [$this->batch()->getKey()])
                ->orderBy('expiration')
                ->orderBy('serial_number'))
            ->columns([
                TextColumn::make('serial_number')
                    ->label('Unit')
                    ->formatStateUsing(fn (string $state): string => ShortCode::of($state))
                    ->url(fn (BloodUnit $record): ?string => $this->unitUrl($record))
                    ->color('primary')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Blood type')
                    ->state(fn (BloodUnit $record): string => $record->type.($record->rh_factor === 'POSITIVE' ? '+' : '-')),
                TextColumn::make('component')
                    ->label('Component')
                    ->state(fn (BloodUnit $record): string => BloodComponent::tryFrom((string) $record->component)?->getLabel() ?? (string) $record->component)
                    ->badge()
                    ->color('gray'),
                // A unit that has left is not this facility's now: only where it went, never its state.
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (BloodUnit $record): string => $this->fate($record)['label']
                        ?? ($record->status === BloodUnitStatus::Quarantined ? 'Still in screening' : $record->status->getLabel()))
                    ->description(fn (BloodUnit $record): ?string => $this->fate($record)['detail'])
                    ->badge()
                    ->color(fn (BloodUnit $record): string => match (true) {
                        $this->fate($record)['label'] !== null => 'primary',
                        $record->status === BloodUnitStatus::Stored => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('expiration')->label('Expires')->date('M j, Y'),
            ])
            ->emptyStateHeading('No unit in this batch')
            ->emptyStateDescription('A batch with no unit is cancelled.');
    }

    /**
     * Where a unit that has left the batch is: its label and a detail, or both null while it is still in the batch. The unit's
     * "stored" entry written with the batch says who stored it last: the receiving facility, this one (taken back), or another.
     *
     * @return array{label: string|null, detail: string|null}
     */
    private function fate(BloodUnit $unit): array
    {
        $batch = $this->batch();

        if ((string) $unit->batch_id === (string) $batch->getKey()) {
            return ['label' => null, 'detail' => null];
        }

        $stored = BloodUnitTimeline::query()
            ->where('blood_id', $unit->getKey())
            ->where('batch_id', $batch->getKey())
            ->where('action', BloodUnitAction::Stored->value)
            ->orderByDesc('occured_at')
            ->first();
        $receiver = BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->value('id');
        $by = (int) $stored?->bsf_verified_id_at_time;

        return match (true) {
            $receiver !== null && $by === (int) $receiver => ['label' => 'Received', 'detail' => 'by '.($batch->destination?->display_name ?? 'the receiving facility')],
            $by === (int) $batch->from_verified_bsf_id => ['label' => 'Returned to stock', 'detail' => null],
            default => ['label' => 'Back in the system', 'detail' => null],
        };
    }

    /** The unit's page, or for a unit that is not this facility's now its record of it from when it let it go. */
    private function unitUrl(BloodUnit $unit): ?string
    {
        if ((int) $unit->kept_by_verified_bsf === (int) $this->batch()->from_verified_bsf_id) {
            return BloodUnitResource::getUrl('view', ['record' => $unit]);
        }

        $snapshot = BloodUnitCustodySnapshot::query()
            ->where('blood_id', $unit->getKey())
            ->where('bsf_verified_id', $this->batch()->from_verified_bsf_id)
            ->latest('released_at')
            ->first();

        return $snapshot === null ? null : TransferredUnitResource::getUrl('view', ['record' => $snapshot]);
    }

    private function batch(): BloodBatch
    {
        /** @var BloodBatch $batch */
        $batch = $this->getOwnerRecord();

        return $batch;
    }
}
