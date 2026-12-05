<?php

namespace App\Services\Search;

use App\Models\BsfStaffAccount;

/**
 * R8.3 (drafted, B168): one kind of thing the header search looks through. A provider finds only what the signed-in staff member may
 * see (R7.4), through the same scope the kind's own list uses, and returns nothing at all for a kind they may not open, so a search
 * never answers whether something exists out of their reach.
 */
interface SearchProvider
{
    /** The group's name in the results. */
    public function label(): string;

    /**
     * The matches, at most `$limit`, and the group's "See all" address when there may be more. Null when the staff member may not
     * search this kind or nothing matched.
     */
    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup;
}
