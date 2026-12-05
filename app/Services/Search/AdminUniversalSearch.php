<?php

namespace App\Services\Search;

use App\Models\User;
use App\Services\Search\Providers\AdminFacilitySearch;
use App\Services\Search\Providers\AdminPeopleSearch;

/**
 * R8.3 (drafted, B168): the app administrator's header search: the people who hold an account, and the facilities. The audit log is
 * left out, since its entries carry personal information that is masked unless a reason is given (R7.3). Not audited, as the facility
 * search is not.
 */
class AdminUniversalSearch
{
    /** @return list<AdminSearchProvider> */
    private function providers(): array
    {
        return [app(AdminPeopleSearch::class), app(AdminFacilitySearch::class)];
    }

    /** @return list<SearchGroup> */
    public function search(string $typed, User $admin): array
    {
        $term = new SearchTerm($typed);

        // The administrator's panel holds no units or requests, so a blood type finds nothing there.
        if (! $term->isUsable() || $term->bloodType() !== null) {
            return [];
        }

        $groups = [];

        foreach ($this->providers() as $provider) {
            $group = $provider->search($admin, $term, UniversalSearch::PER_GROUP);

            if ($group !== null && $group->results !== []) {
                $groups[] = $group;
            }
        }

        return $groups;
    }
}
