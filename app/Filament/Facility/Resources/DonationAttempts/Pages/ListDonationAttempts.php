<?php

namespace App\Filament\Facility\Resources\DonationAttempts\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptTabs;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;

class ListDonationAttempts extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = DonationAttemptResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return DonationAttemptTabs::forFacility();
    }

    /** Opens on the attempts still in progress, which are the ones that can be acted on. */
    public function getDefaultActiveTab(): string|int|null
    {
        return DonationAttemptTabs::DEFAULT;
    }

    /**
     * The Status filter's choices follow the tab, but the filters form was built before the tab changed, so it is
     * built again for the new one.
     */
    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();

        $this->cacheSchema('tableFiltersForm', $this->getTableFiltersForm(...));
    }

    protected function getHeaderActions(): array
    {
        return [
            // R4.1: the wizard finds or adds the person and starts the attempt.
            Action::make('recordDonation')
                ->label('Record donation attempt')
                ->icon(Heroicon::OutlinedPlus)
                ->url(fn (): string => RecordDonationAttempt::getUrl())
                ->authorize(fn (): bool => DonationAttemptResource::canCreate()),
        ];
    }
}
