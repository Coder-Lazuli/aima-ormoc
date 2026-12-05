<?php

namespace App\Filament\Facility\Resources\Batches;

use App\Enums\BloodBatchStatus;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\FacilityMark;
use App\Models\BloodBatch;
use App\Support\ShortCode;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2.10 (drafted, B164): the list of the batches a facility sends (Outbound batches) or that are coming to it (Inbound batches). One
 * definition for both, since the lists read alike: the batch, its status as that side reads it, the other facility, the request, the
 * units and when it last changed. A row opens its side's own page. Each list's query is its resource's, which holds only that
 * facility's own side (R7.4).
 */
class BatchListTable
{
    public static function configure(Table $table, bool $outbound): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label('Batch')
                    ->state(fn (BloodBatch $record): string => $record->reference())
                    ->tooltip(fn (BloodBatch $record): string => (string) $record->getKey())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('id', 'like', self::like($search)))
                    ->weight('semibold'),
                TextColumn::make('state')
                    ->label('Status')
                    ->state(fn (BloodBatch $record): string => $record->stateLabel(forSender: $outbound))
                    ->badge()
                    ->color(fn (BloodBatch $record): string => ($record->stage() ?? $record->status)->getColor())
                    ->icon(fn (BloodBatch $record) => ($record->stage() ?? $record->status)->getIcon()),
                TextColumn::make('facility')
                    ->label($outbound ? 'For' : 'From')
                    ->state(fn (BloodBatch $record): ?string => $outbound ? $record->destination?->display_name : $record->sender?->display_name)
                    ->formatStateUsing(FacilityMark::cell(fn (BloodBatch $record) => $outbound ? $record->destination : $record->sender))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchFacility($query, $search, $outbound)),
                TextColumn::make('request')
                    ->label('Request')
                    ->state(fn (BloodBatch $record): ?string => $record->request_id === null ? null : ShortCode::of((string) $record->request_id))
                    ->tooltip(fn (BloodBatch $record): ?string => $record->request_id === null ? null : (string) $record->request_id)
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('request_id', 'like', self::like($search))),
                TextColumn::make('units_count')->label('Units')->numeric(),
                // When the batch last changed: units added or taken out, handed to a courier, received. Made and handed over are on its page.
                TextColumn::make('updated_at')->label('Updated')->dateTime('M j, Y g:i A')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(BloodBatchStatus::cases())->mapWithKeys(fn (BloodBatchStatus $status): array => [$status->value => $status->getLabel()])->all()),
            ])
            ->recordUrl(fn (BloodBatch $record): string => $outbound
                ? OutboundBatchResource::getUrl('view', ['record' => $record])
                : InboundBatchResource::getUrl('view', ['record' => $record]))
            ->groups(self::groups($outbound))
            ->defaultSort('updated_at', 'desc')
            ->emptyStateHeading('No batch here')
            ->emptyStateDescription($outbound
                ? 'Create a new batch to send units.'
                : 'Another facility sets a batch aside for this one, and it shows here.');
    }

    /**
     * The ways the list can be grouped: by the other facility, by the request a batch is for, or by status. Each is ordered by
     * what its heading says, and a heading is drawn each time that changes.
     *
     * @return list<Group>
     */
    private static function groups(bool $outbound): array
    {
        // The other facility's name and id: the receiver's for a batch this facility sends, the sender's for one coming to it. A verified
        // facility's display name is its shared facility row's (bsf_verified.bsf_id).
        $name = $outbound
            ? '(SELECT display_name FROM blood_service_facilities WHERE blood_service_facilities.id = blood_batches.destination_bsf_id)'
            : '(SELECT blood_service_facilities.display_name FROM blood_service_facilities '
                .'JOIN bsf_verified ON bsf_verified.bsf_id = blood_service_facilities.id WHERE bsf_verified.id = blood_batches.from_verified_bsf_id)';
        $id = $outbound ? 'blood_batches.destination_bsf_id' : 'blood_batches.from_verified_bsf_id';

        return [
            Group::make('facility')
                ->label($outbound ? 'For' : 'From')
                ->collapsible()
                ->getKeyFromRecordUsing(fn (BloodBatch $record): string => $outbound ? 'to-'.$record->destination_bsf_id : 'from-'.$record->from_verified_bsf_id)
                ->getTitleFromRecordUsing(fn (BloodBatch $record): string => ($outbound ? $record->destination?->display_name : $record->sender?->display_name) ?? 'Unknown facility')
                ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query
                    ->orderByRaw($name.' '.($direction === 'desc' ? 'desc' : 'asc'))
                    ->orderByRaw($id)),
            Group::make('request_id')
                ->label('Request')
                ->collapsible()
                ->getKeyFromRecordUsing(fn (BloodBatch $record): string => (string) ($record->request_id ?? 'none'))
                ->getTitleFromRecordUsing(fn (BloodBatch $record): string => $record->request_id === null
                    ? 'No request'
                    : ($record->request?->from_unverified_bsf_id !== null ? 'Paper request ' : 'Request ').ShortCode::of((string) $record->request_id))
                ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderBy('request_id', $direction === 'desc' ? 'desc' : 'asc')),
            Group::make('state')
                ->label('Status')
                ->collapsible()
                ->getKeyFromRecordUsing(fn (BloodBatch $record): string => $record->stateLabel(forSender: $outbound))
                ->getTitleFromRecordUsing(fn (BloodBatch $record): string => $record->stateLabel(forSender: $outbound))
                // Open batches split into waiting and ready by their units.
                ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query
                    ->orderBy('status', $direction === 'desc' ? 'desc' : 'asc')
                    ->orderBy('waiting_units_count', $direction === 'desc' ? 'desc' : 'asc')),
        ];
    }

    /** The other facility's name: the receiver's for an outbound batch, the sender's for an inbound one. */
    private static function searchFacility(Builder $query, string $search, bool $outbound): Builder
    {
        $like = self::like($search);

        return $outbound
            ? $query->whereHas('destination', fn (Builder $facility): Builder => $facility->where('display_name', 'like', $like)->orWhere('full_name', 'like', $like))
            : $query->whereHas('sender', fn (Builder $facility): Builder => $facility->where('display_name', 'like', $like));
    }

    private static function like(string $search): string
    {
        return '%'.addcslashes(trim($search), '\\%_').'%';
    }
}
