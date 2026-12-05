<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\Users\Accounts\AccountTabs;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

/**
 * R1.18: the list of people is a sidebar group of two items: Users, whose queues (All, Staff, Pending,
 * No contact) are tabs on the page (ShowsAccountTabs), and Blocked, for the actors who reach blocked
 * people. Users carries a "!" while anyone is in No contact, since those people need a contact added;
 * the tab carries the same mark.
 */
trait HasPersonsNavigation
{
    /**
     * @return array<int, NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $actor = Filament::auth()->user();

        if ($actor === null || ! static::canViewAny()) {
            return [];
        }

        $tabs = AccountTabs::forActor($actor);
        $sort = (int) static::getNavigationSort() * 10;
        $onList = fn (): bool => request()->routeIs(static::getRouteBaseName().'.*');

        $items = [
            NavigationItem::make(static::getNavigationLabel())
                ->group(static::getNavigationGroup())
                ->icon(Heroicon::OutlinedUsers)
                ->sort($sort)
                ->url(fn (): string => static::getUrl('index'))
                ->isActiveWhen(fn (): bool => $onList() && request()->query('tab') !== 'blocked')
                ->badge(
                    fn (): ?string => isset($tabs['no_contact']) && $tabs['no_contact']->modifyQuery(static::getEloquentQuery())->exists() ? '!' : null,
                    'danger',
                ),
        ];

        if (isset($tabs['blocked'])) {
            $items[] = NavigationItem::make('Blocked')
                ->group(static::getNavigationGroup())
                ->icon(Heroicon::OutlinedNoSymbol)
                ->sort($sort + 1)
                ->url(fn (): string => static::getUrl('index', ['tab' => 'blocked']))
                ->isActiveWhen(fn (): bool => $onList() && request()->query('tab') === 'blocked');
        }

        return $items;
    }
}
