<?php

namespace App\Filament\Facility\Resources\BloodDrives\RelationManagers;

use App\Filament\FacilityMark;
use App\Models\BloodDriveTimeline;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * R5.3-TAC10 — a drive's own history, scoped to what the viewer is entitled to.
 *
 * This is the one domain-log source that does **not** follow R7.5-TAC8's
 * custody-based rule. The requirement names blood drives the exception: a host
 * sees every row for its drives, and a partner facility sees only its own
 * accept / decline / withdraw rows — nothing about the host's management of the
 * drive, and nothing about another partner's answers. The scope that expresses
 * that is `BloodDriveTimeline::scopeVisibleTo()`; the unified R7.5 log reads the
 * same one, so the two views of a partner's history cannot disagree.
 *
 * Read-only by construction. Every row here was written in the same transaction
 * as the change it records (R5.3-TAC5), so a row that can be edited would mean
 * an event that never happened.
 *
 * There is deliberately **no** column naming willing donors. R5.3-EX17 gives a
 * donor's vote to that donor alone and R5.3-TAC15 gives host staff an aggregate
 * count, so a table here that could resolve a vote to a person would break both.
 */
class DriveTimelineRelationManager extends RelationManager
{
    protected static string $relationship = 'timeline';

    protected static ?string $title = 'Drive history';

    /** The page above recorded something: the history is read again (the round trip re-renders the table). */
    #[On('timeline-changed')]
    public function onTimelineChanged(): void {}

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('action')
                    // The model casts this to the enum, so the state here is a
                    // BloodDriveAction rather than the stored string, and its
                    // own label/colour/icon are used rather than restated.
                    ->badge(),
                TextColumn::make('description')
                    ->label('What happened')
                    ->wrap()
                    ->columnSpanFull(),
                // R5.3-TAC9: set only on the invite and the three responses.
                // A host reading their own invite row sees who it was for; a
                // partner never sees that row at all, so the column is the
                // requirement's own disclosure and nothing wider.
                TextColumn::make('partnerBsf.display_name')
                    ->label('Partner facility')
                    ->formatStateUsing(FacilityMark::cell('partnerBsf'))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('recordedBy.user.name')
                    ->label('Recorded by')
                    // R5.3-TAC7: always an administrator — the host's for every
                    // action except the partner's own three responses.
                    ->placeholder('—'),
                // This table has no `occured_at` (R5.3-TAC8), so `created_at` is
                // the event time and is labelled as such rather than as an
                // insertion timestamp.
                TextColumn::make('created_at')
                    ->label('When')
                    ->moment()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            // The visibility rule, applied as a query so the partner's own view
            // is narrower than the host's rather than filtered client-side.
            ->modifyQueryUsing(function (Builder $query): Builder {
                // Resolved through the panel's guard rather than whatever
                // `auth()` happens to default to: this runs inside a relation
                // manager on the facility panel, whose staff account lives on the
                // `facility` guard. Reading the wrong one silently yields no
                // staff account and — via the fail-closed branch below — an
                // empty table rather than an error, so the guard is named
                // explicitly rather than inherited.
                $staff = Filament::auth()->user()?->bsfStaffAccount;

                if ($staff?->bsfVerified === null) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->visibleTo($staff->bsfVerified);
            })
            // One screen showing a drive's whole history is the point of the
            // resource, so paging it hides rows a reader needs to see.
            ->paginated(false)
            ->columnManager(false)
            ->emptyStateHeading('No history yet')
            ->emptyStateDescription('Every change to this drive is recorded here as it happens.');
    }
}
