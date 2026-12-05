<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestTabs;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/** R5.1: Our Requests, the requests this facility administers, private and published. */
class ListBloodRequests extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = BloodRequestResource::class;

    protected static ?string $title = 'Our Requests';

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return BloodRequestTabs::ours();
    }

    /** Opens on the requests still waiting for units, where staff work. */
    public function getDefaultActiveTab(): string|int|null
    {
        return 'needs_units';
    }

    protected function getTableQuery(): Builder|Relation|null
    {
        return BloodRequestTabs::oursBase(parent::getTableQuery(), Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Record blood request')
                ->authorize('create')
                ->visible(fn (): bool => BloodRequestResource::canCreate()),
        ];
    }
}
