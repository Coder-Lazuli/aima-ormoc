<?php

namespace App\Filament\Facility\Resources\DonationAttempts;

use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Models\DonationAttempt;
use App\Services\Donations\DonationTargetService;
use App\Support\When;
use Filament\Forms\Components\DateTimePicker;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.1's queue.
 *
 * This is a triage surface: name, type against the stated target, status, when the last
 * event happened, and where the donation is aimed. It carries no actions at all: a row is
 * just a way into one donor, and the attempt's own page (`ViewDonationAttempt`) holds every
 * stage and every way out.
 */
class DonationAttemptTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withMax('timeline', 'occured_at'))
            ->columns([
                TextColumn::make('donor.profile.full_name')
                    ->label('Donor')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('donor.profile', fn (Builder $q) => $q
                            ->where('last_name', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('middle_name', 'like', "%{$search}%")
                            ->orWhere('suffix', 'like', "%{$search}%"))),
                TextColumn::make('blood_type_and_rh')
                    ->label('Blood type')
                    // The rounded tile of the other lists (resources/views/filament/hooks/type-tile.blade.php), in the
                    // colour of how it compares with the target.
                    ->badge()
                    ->size(TextSize::Large)
                    // A column with no value shows only its placeholder and none of the words under it, so a blocked
                    // attempt whose donor has no type yet gets a dash to carry them.
                    ->state(fn (DonationAttempt $record): ?string => self::bloodTypeLabel($record)
                        ?? (self::blockedReason($record) !== null ? '—' : null))
                    // B93: said only when something is wrong, in one term whatever the cause (the request closed, its
                    // facility suspended, nothing left waiting, or the donor's type cannot give toward it); the reason is
                    // on hover and on the attempt's page. A target that fits, a type not yet known and a walk-in say
                    // nothing, and only a blocked target has a colour of its own.
                    ->description(fn (?DonationAttempt $record): ?string => $record !== null && self::blockedReason($record) !== null
                        ? 'Target blocked'
                        : null)
                    ->tooltip(fn (?DonationAttempt $record): ?string => $record === null ? null : self::blockedReason($record))
                    ->color(fn (?DonationAttempt $record): string => $record !== null && self::blockedReason($record) !== null
                        ? 'danger'
                        : 'gray')
                    ->placeholder('—'),
                // A donation still in progress is one of five waiting stages, all alike: the words say which, so it is a
                // plain badge with no colour and no icon. Colour is for how an attempt ended (donated, deferred, cancelled).
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (DonationAttemptStatus $state): string => $state->isOpen() ? 'gray' : $state->getColor())
                    ->icon(fn (DonationAttemptStatus $state): ?bool => $state->isOpen() ? false : null),
                // When the last thing happened to this attempt, from its timeline (the start,
                // before there is any event). Read as how long ago, since for an attempt in progress that is how long
                // the donor has been waiting; hovering shows the moment itself.
                TextColumn::make('last_event')
                    ->label('Last event')
                    ->state(fn (DonationAttempt $record) => $record->timeline_max_occured_at ?? $record->started_at)
                    ->formatStateUsing(fn ($state): ?string => When::ago($state))
                    ->tooltip(fn ($state): ?string => When::full($state))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy('timeline_max_occured_at', $direction)),
                TextColumn::make('donation_intent')
                    ->label('Donation intent')
                    ->state(fn (DonationAttempt $record): string => match (true) {
                        $record->request_id !== null => 'Blood request',
                        $record->walkin_intended_bsf_id !== null => 'Another facility\'s inventory',
                        default => 'This facility',
                    })
                    ->description(fn (DonationAttempt $record): ?string => match (true) {
                        $record->request_id !== null => (string) $record->request_id,
                        $record->walkin_intended_bsf_id !== null => $record->walkinIntendedBsf?->full_name,
                        default => $record->bloodBank?->getFilamentName(),
                    }),
            ])
            ->filters([
                Filter::make('ended_at')
                    ->label('Ended between')
                    ->schema([
                        DateTimePicker::make('from')->label('Ended from')->timezone('Asia/Manila'),
                        DateTimePicker::make('until')->label('Ended until')->timezone('Asia/Manila'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('ended_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->where('ended_at', '<=', $date))),
                // The choices are the statuses of the tab: In progress offers the five waiting stages, not Donated,
                // Deferred or Cancelled. A tab with only one status has nothing to choose, so the filter is not shown
                // there. A stage picked on one tab does not narrow another tab it does not belong to.
                SelectFilter::make('status')
                    ->options(fn ($livewire): array => collect(DonationAttemptTabs::statusesFor($livewire->activeTab ?? null))
                        ->mapWithKeys(fn (DonationAttemptStatus $status): array => [$status->value => $status->getLabel()])
                        ->all())
                    ->visible(fn ($livewire): bool => count(DonationAttemptTabs::statusesFor($livewire->activeTab ?? null)) > 1)
                    ->query(function (Builder $query, array $data, $livewire): Builder {
                        $value = $data['value'] ?? null;
                        $allowed = array_map(fn (DonationAttemptStatus $status): string => $status->value, DonationAttemptTabs::statusesFor($livewire->activeTab ?? null));

                        return filled($value) && in_array($value, $allowed, true) ? $query->where('status', $value) : $query;
                    }),
            ])
            ->groups([
                Group::make('status'),
            ])
            ->recordUrl(fn (DonationAttempt $record): string => DonationAttemptResource::getUrl('view', ['record' => $record]))
            // Newest first, so the attempt a facility is working right now is
            // the first row rather than the last. Sorting ascending buried the
            // live queue under the day's history.
            ->defaultSort('started_at', 'desc');
    }

    private static function blockedReason(DonationAttempt $record): ?string
    {
        return app(DonationTargetService::class)->blockedReason($record);
    }

    /**
     * R4.1: the attempt's own screened type, falling back to the donor's
     * self-declared one. The attempt's value is the one the pipeline was
     * decided on — `CompleteDonationAction` refuses a collected unit that
     * differs — so it is preferred wherever both exist.
     */
    private static function bloodTypeLabel(DonationAttempt $record): ?string
    {
        $type = $record->blood_type ?? $record->donor?->blood_type;
        $rh = $record->rh_factor ?? $record->donor?->rh_factor;

        if ($type === null) {
            return null;
        }

        return $type.match ($rh) {
            'POSITIVE' => '+',
            'NEGATIVE' => '-',
            default => '',
        };
    }
}
