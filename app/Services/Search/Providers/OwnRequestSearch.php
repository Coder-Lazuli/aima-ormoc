<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;

/** R8.3 (drafted, B168): the facility's own requests, the group of the Our Requests list. */
class OwnRequestSearch extends RequestSearch
{
    public function label(): string
    {
        return 'Our requests';
    }

    protected function own(): bool
    {
        return true;
    }

    protected function key(): string
    {
        return 'requests';
    }

    protected function listUrl(string $search): string
    {
        return BloodRequestResource::getUrl('index', ['search' => $search]);
    }
}
