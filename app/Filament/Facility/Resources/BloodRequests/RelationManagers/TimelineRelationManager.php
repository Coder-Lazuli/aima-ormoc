<?php

namespace App\Filament\Facility\Resources\BloodRequests\RelationManagers;

use App\Filament\Facility\Resources\Concerns\TimelineRelationManager as BaseTimelineRelationManager;
use App\Models\BloodRequest;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

/**
 * B68, R7.4, R7.5: the request's own history, its events and its slots', newest first. See the base class for why this
 * is a RelationManager and why it is read-only.
 *
 * `request_unit_timeline` is visible only to the requesting facility (R7.4), so a facility reading another's published
 * request in Network Requests has no history here, and neither does anyone else.
 */
class TimelineRelationManager extends BaseTimelineRelationManager
{
    protected static string $relationship = 'timeline';

    protected static ?string $title = 'Request history';

    public static function canViewForRecord(Model $ownerRecord, string $pageName): bool
    {
        /** @var BloodRequest $ownerRecord */
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null && (int) $ownerRecord->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    protected function emptyStateHeading(): string
    {
        return 'No request events';
    }

    protected function emptyStateDescription(): string
    {
        return 'This request has no recorded events yet.';
    }

    protected function cardTitle(object $record): string
    {
        return $record->action->getLabel();
    }

    protected function cardContent(object $record): ?string
    {
        // The description says what happened, for a slot which one ("PACKED_RBC requested."); a decline's reason is the note.
        $lines = array_filter([trim($record->description ?? ''), trim($record->notes ?? '')]);

        return $lines === [] ? null : implode("\n", $lines);
    }
}
