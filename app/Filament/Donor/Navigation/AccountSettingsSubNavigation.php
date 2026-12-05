<?php

namespace App\Filament\Donor\Navigation;

use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Donor\Pages\AccountNotifications;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

/**
 * The shared top sub-navigation for the donor's account settings pages.
 *
 * Account settings cannot use a cluster: its Security page is the special
 * auth.profile EditProfile page, which registers outside cluster routing.
 * These explicit items render through the same sub-navigation tabs component
 * as clusters. Account groups personal information, contacts, location sharing
 * and donor access; Security contains authentication controls.
 *
 * @return array<NavigationItem>
 */
class AccountSettingsSubNavigation
{
    public static function items(): array
    {
        return [
            NavigationItem::make('Account')
                ->url(fn (): string => AccountContacts::getUrl(panel: 'donor'))
                ->icon(Heroicon::OutlinedIdentification)
                ->sort(1)
                ->isActiveWhen(fn (): bool => request()->routeIs('filament.donor.pages.account-contacts')),
            NavigationItem::make('Notifications')
                ->url(fn (): string => AccountNotifications::getUrl(panel: 'donor'))
                ->icon(Heroicon::OutlinedBell)
                ->sort(2)
                ->isActiveWhen(fn (): bool => request()->routeIs('filament.donor.pages.account-notifications')),
            NavigationItem::make('Security')
                ->url(fn (): string => route('filament.donor.auth.profile'))
                ->icon(Heroicon::OutlinedShieldCheck)
                ->sort(3)
                ->isActiveWhen(fn (): bool => request()->routeIs('filament.donor.auth.profile')),
        ];
    }
}
