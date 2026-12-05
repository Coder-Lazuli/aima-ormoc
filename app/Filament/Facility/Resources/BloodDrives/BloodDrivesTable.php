<?php

namespace App\Filament\Facility\Resources\BloodDrives;

use App\Filament\Facility\Resources\BloodDrives\Pages\ViewBloodDrive;
use App\Filament\FacilityMark;
use App\Models\BloodDrive;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R5.3 — the drive list.
 *
 * Read-only on purpose: every mutation on a drive is an action on its own view
 * page, because each one carries a gate and a timeline entry that a form save
 * would flatten together.
 *
 * The willing headcount is resolved once per table render rather than per row,
 * and it is an **aggregate only** — R5.3-TAC15 gives host staff a count and
 * never identities, and R5.3-EX17 keeps the rows themselves visible to the donor
 * who cast them alone. No column here can name a donor.
 */
class BloodDrivesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // R5.3-EX1: a station may host, so the host's kind is worth
                // showing - a reader would otherwise assume only banks do this.
                TextColumn::make('headedBy.display_name')
                    ->label('Hosted by')
                    ->formatStateUsing(FacilityMark::cell('headedBy'))
                    ->sortable()
                    ->toggleable(),
                // How many facilities are partnering, invited or accepted. A facility that has itself been invited and
                // has not answered also reads "Invited", so its own unanswered invitations stand out in the list.
                TextColumn::make('partners_count')
                    ->label('Partner facilities')
                    ->counts('partners')
                    ->badge()
                    ->state(fn (BloodDrive $record): array => [
                        (string) $record->partners_count,
                        ...(self::isInvited($record) ? ['Invited'] : []),
                    ])
                    ->color(fn (string $state): string => $state === 'Invited' ? 'danger' : 'gray')
                    ->sortable(),
                // R5.3-EX5: the time phase and the cancellation are independent
                // dimensions, but one column reads both: a cancelled drive reads
                // Cancelled, with the phase it is in under it, because cancelled is
                // the thing staff need to see first.
                TextColumn::make('phase')
                    ->label('Phase')
                    ->badge()
                    ->state(fn (BloodDrive $record): string => $record->isCancelled() ? 'Cancelled' : self::phase($record))
                    ->description(fn (BloodDrive $record): ?string => $record->isCancelled() ? self::phase($record) : null)
                    ->color(fn (BloodDrive $record): string => match (true) {
                        $record->isCancelled() => 'danger',
                        $record->isFinished() => 'gray',
                        $record->isOngoing() => 'success',
                        default => 'info',
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('start', $direction)),
                TextColumn::make('venue_name')
                    ->label('Venue')
                    ->searchable(),
                TextColumn::make('start')
                    ->label('Starts')
                    // The year only when it is not this one: "Nov 20, 8:00 AM", or "Jan 9, 2027, 8:00 AM".
                    ->formatStateUsing(fn (BloodDrive $record): string => $record->start->format($record->start->isCurrentYear() ? 'M j, g:i A' : 'M j, Y, g:i A'))
                    ->sortable(),
                TextColumn::make('end')
                    ->label('Ends')
                    ->moment()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('willing_donors_with_active_accounts_count')
                    ->label('Willing donors')
                    ->suffix(' donors')
                    ->sortable(),
                TextColumn::make('organization_partners')
                    ->label('Organizations')
                    ->badge()
                    ->state(fn (BloodDrive $record): string => is_array($record->organization_partners)
                        ? implode(', ', $record->organization_partners)
                        : '—')
                    ->placeholder('None')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            // The drive that starts soonest first where staff plan (Invitations, Upcoming, Ongoing); the most recent
            // first on the rest (All, Finished, Cancelled). A column the staff sort by comes before this.
            ->defaultSort(fn (Builder $query, $livewire): Builder => in_array($livewire->activeTab ?? null, BloodDriveTabs::SOONEST_FIRST, true)
                ? $query->orderBy($query->getModel()->qualifyColumn('start'))
                : $query->orderByDesc($query->getModel()->qualifyColumn('start')))
            ->recordUrl(fn (BloodDrive $record): string => ViewBloodDrive::getUrl(['record' => $record]))
            ->filters([
                Filter::make('confirmed_participation')
                    ->label('Hosted or accepted participation')
                    ->query(fn (Builder $query): Builder => BloodDriveTabs::confirmedParticipation($query)),
                Filter::make('has_links')
                    ->label('Has linked records')
                    ->query(fn (Builder $query): Builder => $query->whereHas('donationAttempts')),
            ])
            ->paginated([15, 30, 60])
            ->emptyStateHeading('No blood drives')
            ->emptyStateDescription('Create one to start coordinating collection at a venue.');
    }

    /** The time phase of a drive: Upcoming, Ongoing or Finished. */
    private static function phase(BloodDrive $record): string
    {
        return match (true) {
            $record->isFinished() => 'Finished',
            $record->isOngoing() => 'Ongoing',
            default => 'Upcoming',
        };
    }

    /** This facility has been invited to partner on the drive and has not answered. */
    private static function isInvited(BloodDrive $record): bool
    {
        $facilityId = Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id;

        return $facilityId !== null
            && $record->partners->contains(fn ($partner): bool => (int) $partner->partner_bsf_id === (int) $facilityId && $partner->accepted_at === null);
    }
}
