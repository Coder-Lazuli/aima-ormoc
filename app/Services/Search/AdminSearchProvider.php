<?php

namespace App\Services\Search;

use App\Models\User;

/**
 * R8.3 (drafted, B168): one kind of thing the app administrator's header search looks through. As a SearchProvider does for facility
 * staff, it finds only what this administrator may see, through the same query the kind's own list uses, and returns nothing for a
 * kind they may not open.
 */
interface AdminSearchProvider
{
    /** The group's name in the results. */
    public function label(): string;

    /** The matches, at most `$limit`, or null when the administrator may not search this kind or nothing matched. */
    public function search(User $admin, SearchTerm $term, int $limit): ?SearchGroup;
}
