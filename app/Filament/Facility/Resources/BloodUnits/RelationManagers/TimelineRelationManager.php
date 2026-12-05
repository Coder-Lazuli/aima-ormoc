<?php

namespace App\Filament\Facility\Resources\BloodUnits\RelationManagers;

use App\Filament\Facility\Resources\Concerns\TimelineRelationManager as BaseTimelineRelationManager;
use App\Models\BloodUnitTimeline;
use App\Services\BloodRequests\RequestLink;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2's own domain log for a single unit — every screening, crossmatch,
 * reservation, transfer, and intake event recorded against it. See the base
 * class for why this is a RelationManager and why it is read-only.
 */
class TimelineRelationManager extends BaseTimelineRelationManager
{
    protected static string $relationship = 'timeline';

    protected static ?string $title = 'Unit history';

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->description('Recorded events while this facility held the blood unit.');
    }

    /**
     * R7.4 — narrowed to the viewing facility's own custody windows.
     *
     * The facility panel's tenant is a BsfVerified, so its key is exactly what
     * `bsf_verified_id_at_time` holds. Applied on top of the base query rather
     * than inside the shared base class, because the donation-attempt timeline
     * this base class also serves has no such column and scopes by the attempt's
     * blood bank instead.
     *
     * @return Builder<BloodUnitTimeline>
     */
    protected function getTableQuery(): Builder
    {
        return parent::getTableQuery()
            ->visibleToFacility(Filament::getTenant()?->getKey());
    }

    protected function emptyStateHeading(): string
    {
        return 'No unit events';
    }

    protected function emptyStateDescription(): string
    {
        return 'This blood unit has no recorded events yet.';
    }

    protected function cardTitle(object $record): string
    {
        return $record->action->getLabel();
    }

    protected function cardContent(object $record): ?string
    {
        $notes = trim($record->notes ?? '');

        return $notes === '' ? null : $notes;
    }

    /**
     * R5.2, B62: the request an entry is for. A unit set aside for an unverified facility's paper request names it (with
     * its patient, to the facility that made it), since that request is on no list; each opens it when this facility may.
     */
    protected function cardLinks(object $record): array
    {
        $link = $record->request_id === null
            ? null
            : app(RequestLink::class)->for($record->request_id, Filament::auth()->user()?->bsfStaffAccount, withPatient: true);

        return $link === null ? [] : [$link];
    }
}
