<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R5.3 (drafted, B168): blood drives, by venue and address. The set is the one the Blood drives list shows, the facility's own and
 * those it partners on, by the list's own query.
 */
class DriveSearch implements SearchProvider
{
    public function label(): string
    {
        return 'Blood drives';
    }

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! BloodDriveResource::canViewAny()) {
            return null;
        }

        $found = BloodDriveResource::getEloquentQuery()
            ->where(function (Builder $match) use ($term): void {
                foreach ($term->words as $word) {
                    $match->where(fn (Builder $any): Builder => $any
                        ->where('venue_name', 'like', $term->contains($word))
                        ->orWhere('complete_address', 'like', $term->contains($word)));
                }
            })
            ->orderByDesc('start')
            ->limit($limit + 1)
            ->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            'drives',
            $this->label(),
            $found->take($limit)->map(fn (BloodDrive $drive): SearchResult => new SearchResult(
                (string) $drive->venue_name,
                collect([$drive->start->format($drive->start->isCurrentYear() ? 'M j, g:i A' : 'M j, Y, g:i A'), $drive->headedBy?->getFilamentName()])->filter()->implode(' · '),
                BloodDriveResource::getUrl('view', ['record' => $drive]),
            ))->values()->all(),
            $found->count() > $limit ? BloodDriveResource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }
}
