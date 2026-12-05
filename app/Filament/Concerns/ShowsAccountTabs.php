<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\Users\Accounts\AccountTabs;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * R1.18, R1.21: the Users list shows its queues (All, Staff, Pending, No contact) as tabs. Blocked is
 * not a tab: it is the sidebar's own item, so the bar is hidden while it is the queue on screen. No
 * contact carries a "!" while anyone is in it, since those people need a contact added.
 *
 * Used by the admin panel's list and the facility panel's.
 */
trait ShowsAccountTabs
{
    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = AccountTabs::forActor(Filament::auth()->user());

        if (isset($tabs['no_contact'])) {
            $noContact = $tabs['no_contact'];

            $noContact
                ->badge(fn (): ?string => $noContact->modifyQuery(static::getResource()::getEloquentQuery())->exists() ? '!' : null)
                ->badgeColor('danger');
        }

        return $tabs;
    }

    public function getTabsContentComponent(): Component
    {
        $tabs = collect($this->getCachedTabs())->except('blocked')->all();

        return parent::getTabsContentComponent()
            ->tabs($tabs)
            ->hidden($this->activeTab === 'blocked' || count($tabs) < 2);
    }
}
