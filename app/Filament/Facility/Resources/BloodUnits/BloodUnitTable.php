<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Support\BloodTypeOptions;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2's held-stock list. Read-only by construction: the resource refuses
 * update() and delete() outright (BloodUnitPolicy), so every change to a unit
 * is an event recorded from the unit's own page — which is why this table
 * carries no record actions and simply links each row through.
 *
 * Read for scanning rather than for reporting: the status is what staff sort
 * their work by, so it carries the computed standing with it instead of
 * standing as a second badge beside it.
 */
class BloodUnitTable
{
    /** The tabs that mix reserved and free stock, where the Availability filter means something. */
    private static function offersAvailability($livewire): bool
    {
        return in_array($livewire->activeTab, ['all', 'stored'], true);
    }

    private static function onTransferred($livewire): bool
    {
        return $livewire->activeTab === 'transferred';
    }

    /**
     * What a row shows of the unit: its own row, or, on the Transferred tab, what this facility held
     * when it handed the unit over (R7.4). The facility's snapshot is loaded with the list.
     */
    private static function seen(BloodUnit $record, $livewire): BloodUnit|BloodUnitCustodySnapshot
    {
        return self::onTransferred($livewire) ? ($record->custodySnapshots->first() ?? $record) : $record;
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')
                    ->label('Type')
                    ->state(fn (BloodUnit $record, $livewire): string => self::seen($record, $livewire)->type.(self::seen($record, $livewire)->rh_factor === 'POSITIVE' ? '+' : '-'))
                    // The first thing staff look for on a row, so it is a tile like the one on the donor's open requests:
                    // large, bold and rounded (resources/views/filament/hooks/type-tile.blade.php). Grey, like the
                    // component: colour on this list is kept for what needs attention (the status exceptions and the expiry).
                    ->badge()
                    ->size(TextSize::Large)
                    ->color('gray'),
                TextColumn::make('component')
                    ->label('Component')
                    ->state(fn (BloodUnit $record, $livewire): string => BloodComponent::tryFrom((string) self::seen($record, $livewire)->component)?->getLabel() ?? (string) self::seen($record, $livewire)->component)
                    ->badge()
                    ->color('gray'),
                TextColumn::make('serial_number')
                    ->label('Serial number')
                    // The number is long, so the list shows its start and end; hovering shows all of it, and
                    // copying and searching use all of it.
                    ->formatStateUsing(fn (string $state): string => ShortCode::of($state))
                    ->tooltip(fn (BloodUnit $record): string => (string) $record->serial_number)
                    ->copyable()
                    ->copyableState(fn (BloodUnit $record): string => (string) $record->serial_number)
                    ->searchable(),
                // R4.2.9: an external unit may carry its own
                // pre-existing number, which is the identifier its original
                // physical label encodes.
                //
                // Off below `lg`: only an outside-sourced unit has one, so on a
                // narrow screen this is a column of dashes for nearly every row
                // while the columns that decide what to do with a unit are
                // pushed off. It stays in the column manager for anyone at a
                // desk who needs to search by it.
                TextColumn::make('external_serial_number')
                    ->label('Outside serial')
                    ->copyable()
                    ->placeholder('—')
                    ->searchable()
                    ->hiddenFrom('lg'),
                TextColumn::make('external_din')
                    ->label('DIN')
                    ->copyable()
                    ->placeholder('—')
                    ->searchable()
                    ->hiddenFrom('lg'),
                TextColumn::make('external_product_code')
                    ->label('Product code')
                    ->copyable()
                    ->placeholder('—')
                    ->searchable()
                    ->hiddenFrom('lg'),
                // R4.2.2: "reserved" is a computed display distinction, never a stored status. A stored unit that is
                // spoken for is listed under its own status, Reserved, so it reads differently from stock that is free to
                // use. Its real status is still STORED.
                // On the Transferred tab the unit has left: all that is said is that, never its live state.
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (BloodUnit $record, $livewire): BloodUnitStatus|string => match (true) {
                        self::onTransferred($livewire) => 'Transferred',
                        $record->isListedReserved() => 'Reserved',
                        default => $record->displayStatus(),
                    })
                    ->badge()
                    ->color(fn (BloodUnit $record, $livewire): ?string => match (true) {
                        self::onTransferred($livewire) => 'gray',
                        $record->isListedReserved() => 'info',
                        // Ordinary stock is the common case on the list, so it carries no colour: the exceptions are what stand out.
                        $record->displayStatus() === BloodUnitStatus::Stored => 'gray',
                        default => $record->displayStatus()->getColor(),
                    }),
                // Off below `lg` for the same reason as the external code: a
                // facility that collected the unit itself is its own "source", so
                // this names the row's own facility for most of the list.
                TextColumn::make('source')
                    ->label('Source facility')
                    ->state(fn (BloodUnit $record, $livewire): ?string => self::seen($record, $livewire)->sourceBsf?->full_name)
                    ->placeholder('—')
                    ->hiddenFrom('lg'),
                // R4.2.8: display only. A list never writes; the sweep and the
                // pages and actions that meet a unit settle it.
                TextColumn::make('expiration')
                    ->label('Expires')
                    ->state(fn (BloodUnit $record, $livewire) => self::seen($record, $livewire)->expiration)
                    ->moment()
                    ->color(fn (BloodUnit $record, $livewire): ?string => self::onTransferred($livewire) ? null : match (true) {
                        // A discarded unit past its expiration reads as a unit held for discard does.
                        $record->status === BloodUnitStatus::Discarded && $record->expiration?->isPast() => 'danger',
                        default => $record->expiryColor(),
                    })
                    ->sortable(),
                // When something last happened to the unit, as far as this facility may see (R7.4): its latest
                // event time, which is when the step happened, not when it was recorded. On the Transferred tab
                // that is the moment it was handed over, the last thing this facility knows of it.
                TextColumn::make('last_event_at')
                    ->label('Updated')
                    ->state(fn (BloodUnit $record, $livewire) => self::onTransferred($livewire)
                        ? ($record->custodySnapshots->first()?->released_at ?? $record->last_event_at)
                        : $record->last_event_at)
                    ->moment()
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                // R4.2: one blood type (type and Rh together), as on a bag label.
                SelectFilter::make('blood_type')
                    ->label('Blood type')
                    ->options(BloodTypeOptions::combined())
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (! is_string($value) || ! str_contains($value, '|')) {
                            return $query;
                        }

                        [$type, $rhFactor] = explode('|', $value, 2);

                        return $query->where('blood_units.type', $type)->where('blood_units.rh_factor', $rhFactor);
                    }),
                // One or several components, ticked in the browser, so a request asking for more than one can look
                // at all of them at once.
                Filter::make('component')
                    ->label('Component')
                    ->schema([
                        CheckboxList::make('components')
                            ->label('Component')
                            ->options(BloodComponent::options()),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['components'] ?? null)
                        ? $query->whereIn('blood_units.component', $data['components'])
                        : $query)
                    ->indicateUsing(fn (array $data): ?string => filled($data['components'] ?? null)
                        ? 'Component: '.collect($data['components'])->map(fn (string $component): string => BloodComponent::tryFrom($component)?->getLabel() ?? $component)->implode(', ')
                        : null),
                // R4.2.2, R5.4: whether a stored unit is reserved. "Reserved" is stored stock that is spoken for, by a request
                // or a batch; "Not reserved" is "stored unreserved": stored, in no batch, on no request and not past its
                // expiration, the same unit the stock count counts. Only the tabs that mix reserved and free stock offer it
                // (elsewhere every unit is one or the other): the box is shown and hidden by the browser as the tab changes,
                // and the tab decides whether the choice narrows anything. It starts on "Reserved or not", which narrows nothing.
                Filter::make('availability')
                    ->label('Availability')
                    ->default(['availability' => 'any'])
                    ->schema([
                        Select::make('availability')
                            ->label('Availability')
                            ->options(['any' => 'Reserved or not', 'reserved' => 'Reserved', 'unreserved' => 'Not reserved'])
                            ->default('any')
                            ->selectablePlaceholder(false)
                            ->visibleJs("['all', 'stored'].includes(\$wire.activeTab)"),
                    ])
                    ->query(fn (Builder $query, array $data, $livewire): Builder => ! self::offersAvailability($livewire)
                        ? $query
                        : match ($data['availability'] ?? 'any') {
                            'reserved' => $query->storedReserved(),
                            'unreserved' => $query
                                ->where('blood_units.status', BloodUnitStatus::Stored->value)
                                ->whereNull('blood_units.batch_id')
                                ->whereNull('blood_units.request_unit_id')
                                ->where('blood_units.expiration', '>', now()),
                            default => $query,
                        })
                    ->indicateUsing(fn (array $data, $livewire): ?string => self::offersAvailability($livewire)
                        ? match ($data['availability'] ?? 'any') {
                            'reserved' => 'Reserved',
                            'unreserved' => 'Not reserved',
                            default => null,
                        }
                        : null),
            ])
            // A row opens the unit's page; receiving and turning units down are done on Inbound batches (R4.2.10).
            ->recordUrl(fn (BloodUnit $record, $livewire): ?string => match ($livewire->activeTab) {
                'transferred' => ($snapshot = $record->custodySnapshots->first()) !== null
                    ? TransferredUnitResource::getUrl('view', ['record' => $snapshot])
                    : null,
                default => BloodUnitResource::getUrl('view', ['record' => $record]),
            })
            // First-expiry-first-out, ascending: the unit a facility should reach
            // for first is the one whose shelf life runs out first.
            ->defaultSort('expiration')
            ->paginated([10, 25, 50])
            ->emptyStateIcon(Heroicon::OutlinedInbox)
            ->emptyStateHeading('No units held')
            ->emptyStateDescription('This facility holds no blood units right now. Units it collects, receives, or adds as external units appear here.');
    }
}
