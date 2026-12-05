<?php

namespace App\Filament\Facility\Resources\InboundBatches\RelationManagers;

use App\Enums\BloodComponent;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R4.2.10, R7.4: the units of an inbound batch, as the Units tab of its page, a table laid out as the sender's: the ones still to
 * come and the ones this facility has received from it (Received, first the ones to come). A unit still to come is the sender's,
 * so it shows only what the restricted incoming page shows of it: the unit's number (opening that page when the unit is ready or
 * with a courier), blood type, component, where the unit is, its expiry, its volume and its screening result as Passed or Failed.
 * No donor, history, request or who screened it. A received unit is this facility's own and opens its own page. Read-only:
 * units are taken in by scanning them (Receive units).
 */
class InboundBatchUnitsRelationManager extends RelationManager
{
    protected static string $relationship = 'units';

    protected static ?string $title = 'Units';

    /** The page that holds it has already checked the viewer is the batch's receiver. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return true;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return (string) InboundBatchResource::listedUnits($ownerRecord, self::facility())->count();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('A unit still to come is the sending facility\'s until its receipt is confirmed; a received unit is this facility\'s.')
            ->query(fn (): Builder => InboundBatchResource::listedUnits($this->batch(), self::facility()))
            // The units still to come first, then the received ones.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->orderByRaw('CASE WHEN batch_id = ? THEN 0 ELSE 1 END', [$this->batch()->getKey()])
                ->orderBy('expiration')
                ->orderBy('serial_number'))
            ->columns([
                TextColumn::make('serial_number')
                    ->label('Unit')
                    ->formatStateUsing(fn (string $state): string => ShortCode::of($state))
                    ->url(fn (BloodUnit $record): ?string => InboundBatchResource::unitUrl($record, $this->batch()))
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
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (BloodUnit $record): string => InboundBatchResource::unitStage($record, $this->batch()))
                    ->badge()
                    ->color(fn (BloodUnit $record): string => match (InboundBatchResource::unitStage($record, $this->batch())) {
                        'Received' => 'primary',
                        'Still in screening' => 'warning',
                        'In transit' => 'info',
                        default => 'success',
                    }),
                TextColumn::make('expiration')->label('Expires')->date('M j, Y'),
                TextColumn::make('volume')
                    ->label('Volume')
                    ->state(fn (BloodUnit $record): string => $record->current_approx_volume_ml.' mL'),
                TextColumn::make('screening')
                    ->label('Screening')
                    ->state(fn (BloodUnit $record): string => $record->screeningResult()?->getLabel() ?? 'Not screened yet'),
            ])
            ->emptyStateHeading('No unit in this batch');
    }

    /** This facility's `bsf_verified` id: the one a receipt is written under. */
    private static function facility(): int
    {
        return (int) (Filament::getTenant()?->getKey() ?? 0);
    }

    private function batch(): BloodBatch
    {
        /** @var BloodBatch $batch */
        $batch = $this->getOwnerRecord();

        return $batch;
    }
}
