<?php

namespace App\Filament\Facility\Resources\Concerns;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Support\Icons\Heroicon;

/**
 * The layout of a batch's page, the sender's and the receiver's, as a request's page has it: the summary and the record are
 * the Overview, and the units and the history are tabs beside it, in one contained strip (R4.2.10).
 */
trait HasBatchPageLayout
{
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): string
    {
        return 'Overview';
    }

    public function getContentTabIcon(): Heroicon
    {
        return Heroicon::OutlinedCube;
    }

    /** Filament builds the combined strip uncontained; wrap it in the usual card. */
    public function getRelationManagersContentComponent(): Component
    {
        $component = parent::getRelationManagersContentComponent();

        return $component instanceof Tabs ? $component->contained() : $component;
    }
}
