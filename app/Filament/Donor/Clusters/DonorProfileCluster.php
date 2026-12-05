<?php

namespace App\Filament\Donor\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Support\Icons\Heroicon;

/**
 * My donor profile: the donor's donation-related information, grouped behind
 * one sidebar destination with top sub-navigation across its member pages.
 *
 * Cluster::mount() redirects to the first visible member, so member
 * $navigationSort order sets the landing page (Overview first).
 */
class DonorProfileCluster extends Cluster
{
    protected static ?string $title = 'My donor profile';

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedIdentification;

    /**
     * No sidebar entry: the donor user menu is the only entry point. Home
     * keeps the panel-root redirect satisfied as the first sidebar item.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
}
