<?php

namespace App\Filament\Facility\Resources\BloodRequests;

use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\FacilityMark;
use App\Models\BloodRequest;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BloodRequestTable
{
    /**
     * R7.4: patient identity belongs to the requesting facility alone. A
     * published request is readable network-wide, but its patient name is not
     * part of that - so the whole column is absent for a peer facility rather
     * than present-but-blank, which would still disclose the reference-to-
     * patient link the requirement exists to close.
     *
     * Nullable because Filament evaluates `visible()` without a record when
     * deciding the header, and a header has no record to be "own" about.
     */
    private static function isOwn(?BloodRequest $record): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $record !== null
            && $staff !== null
            && (int) $record->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    /** A by-name search on one of this facility's own requests: never another facility's, even if the list's scope changed (R7.4). */
    private static function searchOwn(Builder $query, string $column, string $search): Builder
    {
        return $query
            ->where('from_verified_bsf_id', (int) Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id)
            ->where($column, 'like', '%'.addcslashes(trim($search), '\%_').'%');
    }

    /**
     * R5.1: Our Requests is this facility's own list and Network Requests is other facilities' published
     * ones, so each drops the column that would be the same on every row: the patient and visibility of a
     * request that is not ours, and the facility of one that is.
     */
    public static function configure(Table $table): Table
    {
        $network = $table->getLivewire() instanceof ListNetworkBloodRequests;

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('ongoingAttempts'))
            ->columns([
                // R5.2: a slot matches on the exact (type, rh_factor) pair, so the
                // pair is one atomic fact and reads as one here too - in the
                // notation blood banks already use on a bag label.
                TextColumn::make('blood_type')
                    ->label('Blood type')
                    // The first thing staff look for on a row: the rounded tile of Our Units, in the colour of the
                    // request's status beside it (resources/views/filament/hooks/type-tile.blade.php).
                    ->badge()
                    ->size(TextSize::Large)
                    ->state(fn (BloodRequest $record): string => BloodRequestDisplay::bloodType($record))
                    ->color(fn (BloodRequest $record): string => BloodRequestDisplay::statusColor($record)),
                // R5.1: sorting by status is the "oldest still-pending"
                // question, which is directly actionable - status = PENDING is
                // the gate on the only forward action.
                //
                // is_emergency is presentation and prioritization only, so it joins the status of a
                // request that is still open ("Pending Emergency") and turns it red; a finished
                // request reads as it finished.
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->sortable()
                    ->state(fn (BloodRequest $record): string => BloodRequestDisplay::statusLabel($record))
                    ->color(fn (BloodRequest $record): string => BloodRequestDisplay::statusColor($record))
                    ->description(fn (BloodRequest $record): string => BloodRequestDisplay::slotProgress($record)),
                // R8.1: what a request is found, scanned and read out by, and the only identity a search on Network Requests uses.
                TextColumn::make('id')
                    ->label('Reference')
                    ->fontFamily(FontFamily::Mono)
                    // R5.1: on Our Requests a request is private (a gray lock) or published (a green globe), shown before
                    // the reference. On Network Requests every request is published, so there is nothing to tell.
                    ->icon(fn (BloodRequest $record): ?Heroicon => $network ? null : ($record->published_at === null ? Heroicon::OutlinedLockClosed : Heroicon::OutlinedGlobeAlt))
                    ->iconColor(fn (BloodRequest $record): string => $record->published_at === null ? 'gray' : 'success')
                    // The code is long, so the list shows its start and end; hovering shows all of it.
                    ->formatStateUsing(fn (string $state): string => ShortCode::of($state))
                    ->copyableState(fn (BloodRequest $record): string => (string) $record->getKey())
                    ->tooltip(fn (BloodRequest $record): string => (string) $record->getKey())
                    ->searchable(),
                // R7.4: the open donation attempts bound to the request, the figure the public card gives.
                TextColumn::make('ongoing_attempts_count')
                    ->label('Donations ongoing')
                    ->sortable(),
                // R5.1/R7.4: the request is patient-directed, so the patient's
                // name is what the requesting facility identifies it by - and
                // it is that facility's alone.
                //
                // Searchable on Our Requests only, and only among this facility's
                // own requests: a by-name search over the network would answer
                // "does this stranger's patient go by that name" - the exact
                // oracle R7.4 exists to close. The column is absent from
                // Network Requests, and its search matches nothing of another
                // facility's even if the list's own scope were to change.
                //
                // Blank for a peer, never absent: Filament evaluates a column's
                // visible() once with no record, so gating the column on the
                // viewer dropped it for the owning facility too.
                TextColumn::make('patient_name')
                    ->label('Patient')
                    ->visible(! $network)
                    ->state(fn (?BloodRequest $record): ?string => self::isOwn($record)
                        ? BloodRequestDisplay::patientName($record)
                        : null)
                    ->searchable(! $network, query: fn (Builder $query, string $search): Builder => self::searchOwn($query, 'patient_name', $search))
                    // R2.7: the anonymizing scrub nulls the name ten years on,
                    // so a long-lived request shows a placeholder.
                    ->placeholder('Anonymized'),
                // R5.1, B163: the physician who ordered it, held to the requesting facility like the patient
                // (R7.4), so it is searched the same way: on Our Requests, among its own requests only.
                TextColumn::make('physician')
                    ->label('Physician')
                    ->visible(! $network)
                    ->toggleable()
                    ->state(fn (?BloodRequest $record): ?string => self::isOwn($record) ? $record->physician : null)
                    ->searchable(! $network, query: fn (Builder $query, string $search): Builder => self::searchOwn($query, 'physician', $search))
                    // R2.7: cleared with the patient's name ten years on.
                    ->placeholder('Anonymized'),
                // R7.4: safe to show network-wide. A peer facility only reaches
                // this row at all once published_at is set (scopeVisibleTo), and
                // R7.4's facility tier opens the parent blood_requests fields
                // to all verified BSFs - it is patient identity alone that is
                // held back, in the column above.
                TextColumn::make('fromBsfVerified.display_name')
                    ->label('Facility')
                    ->formatStateUsing(FacilityMark::cell('fromBsfVerified'))
                    ->visible($network),
                TextColumn::make('requested_at')
                    ->label('Requested')
                    ->moment()
                    ->sortable(),
            ])
            // R7.4: Network Requests is searched by reference alone (the patient and physician are
            // not searchable there, see above); Our Requests also by patient and physician name.
            // Saying so beats letting staff conclude the list is broken.
            ->searchPlaceholder($network ? 'Search by request reference' : 'Search by reference, patient or physician')
            ->filters([
                TernaryFilter::make('is_emergency')->label('Emergency'),
                SelectFilter::make('published')
                    ->label('Visibility')
                    ->visible(! $network)
                    ->options([
                        'published' => 'Published',
                        'private' => 'Private',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        ($data['value'] ?? null) === 'published' => $query->whereNotNull('published_at'),
                        ($data['value'] ?? null) === 'private' => $query->whereNull('published_at'),
                        default => $query,
                    }),
            ])
            // The row is the way into the record: ListRecords falls back to its view URL.
            // Requests still being worked: emergencies first, then the one that has waited longest, as the pickers
            // do. The rest (All, Done, Cancelled, Closed) newest first. A column the staff sort by comes before this.
            ->defaultSort(function (Builder $query, $livewire): Builder {
                $requested = $query->getModel()->qualifyColumn('requested_at');

                return in_array($livewire->activeTab ?? null, BloodRequestTabs::OPEN, true)
                    ? $query->orderByDesc($query->getModel()->qualifyColumn('is_emergency'))->orderBy($requested)
                    : $query->orderByDesc($requested);
            });
    }
}
