<?php

namespace App\Filament\Facility\Resources\BloodUnits\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitTabs;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class ListBloodUnits extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = BloodUnitResource::class;

    protected static ?string $title = 'Our Units';

    /**
     * The tabs, each limited to a different part of what this facility may see (BloodUnitTabs).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return BloodUnitTabs::forFacility(Filament::getTenant());
    }

    /** Opens on the stock that can be used, where staff work; a link that names a tab (?tab=inbound) still opens that one. */
    public function getDefaultActiveTab(): string|int|null
    {
        return 'stored';
    }

    /**
     * Held or inbound, the two things this page may show; each tab narrows from there. Not the
     * resource's custodian-only query, which would hide the Inbound tab's units.
     */
    protected function getTableQuery(): Builder|Relation|null
    {
        $facility = Filament::getTenant();

        $query = BloodUnitTabs::base(
            static::getResource()::getModel()::query()->with([
                'keptBy', 'sourceBsf', 'destinationBsf', 'requestUnit',
                'custodySnapshots' => fn ($snapshot) => $snapshot->where('bsf_verified_id', $facility?->getKey())->latest('id')->with('sourceBsf'),
            ])
                // When the unit last had something happen, among the entries this facility may see (R7.4):
                // the latest event time, which is not the moment it was recorded. One grouped read for the page.
                ->withMax(['timeline as last_event_at' => fn ($entries) => $entries->whereNull('voided_at')->visibleToFacility($facility?->getKey())], 'occured_at'),
            $facility,
        );

        // The base is wider than any one tab, so a tab that is not one of ours shows nothing at all.
        return array_key_exists((string) $this->activeTab, $this->getCachedTabs()) ? $query : $query->whereRaw('1 = 0');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add external units')
                ->authorize('addFromOutside')
                ->visible(fn (): bool => BloodUnitResource::canAddFromOutside()),
        ];
    }
}
