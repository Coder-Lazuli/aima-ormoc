<?php

namespace App\Filament\Facility\Resources\DomainLogs;

use App\Models\DomainLog;
use App\Models\FacilityPersonnel;
use App\Services\BloodRequests\RequestLink;
use App\Services\DomainLogs\DomainLogQuery;
use App\Support\DomainLogSource;
use App\Support\Label;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DomainLogTable
{
    /** @return array{label: string, url: string|null}|null */
    private static function requestLink(DomainLog $record): ?array
    {
        return app(RequestLink::class)->for($record->request, Filament::auth()->user()?->bsfStaffAccount, withPatient: false);
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // R7.5: the real-world event time, never created_at. A backdated
                // entry has to sort into when it actually happened.
                TextColumn::make('occured_at')
                    ->label('Occurred')
                    ->moment()
                    ->sortable()
                    ->description(fn (DomainLog $record): string => $record->recordedBy?->user?->name ?? 'System'),

                TextColumn::make('source')
                    ->label('Source')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(
                        fn (string $state): string => DomainLogSource::tryFrom($state)?->getLabel() ?? $state
                    ),

                TextColumn::make('action')
                    ->label('Action')
                    ->badge()
                    ->state(fn (DomainLog $record): string => $record->actionLabel())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('action', 'like', '%'.Label::toCode($search).'%')),

                TextColumn::make('description')
                    ->label('Description')
                    ->description(fn (DomainLog $record): string => $record->subjectLabel())
                    ->searchable()
                    ->placeholder('—')
                    ->limit(40)
                    ->tooltip(function (TextColumn $column): ?string {
                        $state = $column->getState();

                        if (strlen($state) <= $column->getCharacterLimit()) {
                            return null;
                        }

                        return $state;
                    }),

                // B62: the request an entry is for, named (a paper request by where it came from, with no patient: this log
                // holds no names) and opened when this facility may open it.
                TextColumn::make('request')
                    ->label('Request')
                    ->state(fn (DomainLog $record): ?string => self::requestLink($record)['label'] ?? null)
                    ->url(fn (DomainLog $record): ?string => self::requestLink($record)['url'] ?? null)
                    ->color(fn (DomainLog $record): ?string => (self::requestLink($record)['url'] ?? null) === null ? null : 'primary')
                    ->placeholder('—')
                    ->toggleable(),

                // Per-source, never a single unified "corrected" flag: R4.2.8's
                // void and R4.2.4's deferral lift are different facts.
                TextColumn::make('correction')
                    ->label('Correction')
                    ->badge()
                    ->state(fn (DomainLog $record): ?string => $record->correctionLabel())
                    ->color(fn (?string $state): string => match ($state) {
                        'corrected' => 'warning',
                        'deferral lifted' => 'info',
                        default => 'gray',
                    })
                    ->toggleable(),
            ])
            // B62: the subject opens its record. Unlinked rows (no subject) stay inert.
            ->recordUrl(fn (DomainLog $record): ?string => DomainLogLinks::subject($record))
            ->filters([
                // R3.8: set by the "View domain log" button on a listed person's page, so it has no field of its own.
                Filter::make('personnel')
                    ->schema([Hidden::make('person')])
                    ->query(fn (Builder $query, array $data): Builder => blank($data['person'] ?? null)
                        ? $query
                        : self::personLog($query, $data['person']))
                    ->indicateUsing(fn (array $data): ?string => blank($data['person'] ?? null)
                        ? null
                        : 'Person: '.(self::person($data['person'])?->name ?? 'unknown')),

                // R7.5 names a source filter because the fourth source (blood
                // drives) mixes recruitment/event coordination in with clinical
                // activity. Driven off the enum, so it can never offer a
                // selection the union does not return.
                SelectFilter::make('source')
                    ->label('Source')
                    ->options(collect(DomainLogSource::cases())
                        ->mapWithKeys(fn (DomainLogSource $source): array => [$source->value => $source->getLabel()])
                        ->all())
                    ->placeholder('All sources'),

                Filter::make('occured_at')
                    ->label('Occurred between')
                    ->schema([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(
                            $data['from'] ?? null,
                            fn (Builder $query, string $date): Builder => $query->whereDate('occured_at', '>=', $date),
                        )
                        ->when(
                            $data['until'] ?? null,
                            fn (Builder $query, string $date): Builder => $query->whereDate('occured_at', '<=', $date),
                        )),
            ])
            ->defaultSort('occured_at', 'desc')
            ->paginated([25, 50, 100]);
    }

    /**
     * R3.8: the listed person a person filter names, or null when there is none (a stale link) or the viewer may not
     * see them: another facility's person is never named to this one.
     */
    public static function person(mixed $id): ?FacilityPersonnel
    {
        if (! is_numeric($id)) {
            return null;
        }

        $person = FacilityPersonnel::query()->find($id);

        return $person !== null && (Filament::auth()->user()?->can('view', $person) ?? false) ? $person : null;
    }

    /** One person's log; a person who does not exist has none, rather than showing every row. */
    private static function personLog(Builder $query, mixed $id): Builder
    {
        $person = self::person($id);

        return $person === null ? $query->whereRaw('1 = 0') : DomainLogQuery::forPerson($query, $person);
    }
}
