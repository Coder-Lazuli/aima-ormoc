<?php

namespace App\Services\Search;

use App\Models\BsfStaffAccount;
use App\Services\Search\Providers\DonorSearch;
use App\Services\Search\Providers\DriveSearch;
use App\Services\Search\Providers\FacilitySearch;
use App\Services\Search\Providers\InboundBatchSearch;
use App\Services\Search\Providers\NetworkRequestSearch;
use App\Services\Search\Providers\OtherPersonnelSearch;
use App\Services\Search\Providers\OutboundBatchSearch;
use App\Services\Search\Providers\OwnRequestSearch;
use App\Services\Search\Providers\PatientSearch;
use App\Services\Search\Providers\PhysicianSearch;
use App\Services\Search\Providers\StaffSearch;
use App\Services\Search\Providers\UnitSearch;

/**
 * R8.3 (drafted, B168): the header search. It asks each kind of thing for its few best matches and returns the groups that found
 * something, in the order the sidebar reads. What a staff member may see is each provider's own rule, kept beside the list it
 * mirrors, so there is no second copy of R7.4 here; this class only joins them.
 *
 * Searching is not audited (decided with the owner): a search is a look, as opening a list is.
 */
class UniversalSearch
{
    public const PER_GROUP = 5;

    /**
     * A blood type (A+, O-) is asked of what carries one, the requests and the units; a name or a reference is asked of everything.
     *
     * @return list<SearchProvider>
     */
    private function providers(SearchTerm $term): array
    {
        if ($term->bloodType() !== null) {
            return [app(OwnRequestSearch::class), app(NetworkRequestSearch::class), app(UnitSearch::class)];
        }

        return [
            app(OwnRequestSearch::class),
            app(NetworkRequestSearch::class),
            app(UnitSearch::class),
            app(InboundBatchSearch::class),
            app(OutboundBatchSearch::class),
            app(DriveSearch::class),
            app(DonorSearch::class),
            app(PatientSearch::class),
            app(PhysicianSearch::class),
            app(OtherPersonnelSearch::class),
            app(StaffSearch::class),
            app(FacilitySearch::class),
        ];
    }

    /** @return list<SearchGroup> */
    public function search(string $typed, BsfStaffAccount $staff): array
    {
        $term = new SearchTerm($typed);

        if (! $term->isUsable()) {
            return [];
        }

        $groups = [];

        foreach ($this->providers($term) as $provider) {
            $group = $provider->search($staff, $term, self::PER_GROUP);

            if ($group !== null && $group->results !== []) {
                $groups[] = $group;
            }
        }

        return $groups;
    }
}
