<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Models\BsfStaffAccount;
use App\Models\Donor;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;

/**
 * R8.3, R4.4, R2.2 (drafted, B168): donors, by name only: not by a contact and not by anything else, and the result is the name and
 * nothing more (decided with the owner). The set is the donor directory's own (DonorResource), so it is for blood banks only and
 * leaves out a blocked profile, as the directory does; a blood station finds no donor.
 */
class DonorSearch implements SearchProvider
{
    public function label(): string
    {
        return 'Donors';
    }

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! DonorResource::canViewAny()) {
            return null;
        }

        $found = $term->whereNamed(
            DonorResource::getEloquentQuery()->reorder(),
            ['profiles.last_name', 'profiles.first_name', 'profiles.middle_name'],
        )
            ->with('profile')
            ->orderBy('profiles.last_name')
            ->orderBy('profiles.first_name')
            ->limit($limit + 1)
            ->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            'donors',
            $this->label(),
            $found->take($limit)->map(fn (Donor $donor): SearchResult => new SearchResult(
                (string) $donor->profile?->full_name,
                '',
                DonorResource::getUrl('view', ['record' => $donor]),
            ))->values()->all(),
            $found->count() > $limit ? DonorResource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }
}
