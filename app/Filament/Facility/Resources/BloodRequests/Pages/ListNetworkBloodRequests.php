<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestTabs;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/** R5.1, R7.4: Network Requests, the requests other facilities have published. */
class ListNetworkBloodRequests extends ListRecords
{
    use ReadsSearchFromAddress;

    protected static string $resource = BloodRequestResource::class;

    protected static ?string $title = 'Network Requests';

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return BloodRequestTabs::network();
    }

    /** Opens on the requests that still need units, where another facility can help. */
    public function getDefaultActiveTab(): string|int|null
    {
        return 'needs_units';
    }

    protected function getTableQuery(): Builder|Relation|null
    {
        return BloodRequestTabs::networkBase(parent::getTableQuery(), Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id);
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        return [BloodRequestResource::getNavigationGroup(), BloodRequestResource::getUrl('network') => 'Network Requests'];
    }
}
