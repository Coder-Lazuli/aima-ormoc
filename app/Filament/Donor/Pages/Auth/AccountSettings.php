<?php

namespace App\Filament\Donor\Pages\Auth;

use App\Filament\Auth\AccountSettings as BaseAccountSettings;
use App\Filament\Donor\Navigation\AccountSettingsSubNavigation;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;

/**
 * The donor panel's Security page, which is where the R1.8 forced password
 * change is completed.
 *
 * The shared base already behaves differently depending on whether
 * `users.require_pw_change` is set (no current-password field, immediate
 * confirmation, reuse of the in-force password rejected), so a donor gets the
 * identical gate rather than a donor-specific variant of it.
 *
 * Donor code and donation eligibility live in the donor profile cluster
 * instead (GLOSSARY); identity, contacts, location sharing and donor access
 * live on Account.
 * This page hosts password, trusted devices and MFA, and shares account
 * sub-navigation with Account. Navigation stays
 * empty while the forced gate holds, keeping it focused on its task.
 */
class AccountSettings extends BaseAccountSettings
{
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /**
     * Use the panel's default content width, like the other donor settings
     * pages. The shared base widens admin/facility account settings.
     */
    protected Width|string|null $maxWidth = null;

    protected function showsDonorCodeSection(): bool
    {
        return false;
    }

    protected function showsLiveTrackingSection(): bool
    {
        return false;
    }

    protected function showsPushSection(): bool
    {
        return false;
    }

    public function getSubNavigation(): array
    {
        if ($this->isForcedChange()) {
            return [];
        }

        return AccountSettingsSubNavigation::items();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components($this->getSecuritySections());
    }

    /**
     * The voluntary security content. The forced path reuses the full base
     * content (notice plus focused form); donor sections are already
     * suppressed through the shows*() overrides above.
     *
     * @return array<Component>
     */
    protected function getSecuritySections(): array
    {
        if ($this->isForcedChange()) {
            return $this->getContentSections();
        }

        return [
            $this->getTrustedDevicesSection(),
            $this->getSecuritySection(),

            ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
        ];
    }
}
