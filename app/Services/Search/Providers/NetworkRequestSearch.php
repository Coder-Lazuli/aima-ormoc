<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;

/** R8.3 (drafted, B168): the requests other facilities have published, the group of the Network Requests list. */
class NetworkRequestSearch extends RequestSearch
{
    public function label(): string
    {
        return 'Network requests';
    }

    protected function own(): bool
    {
        return false;
    }

    protected function key(): string
    {
        return 'network_requests';
    }

    protected function listUrl(string $search): string
    {
        return BloodRequestResource::getUrl('network', ['search' => $search]);
    }
}
