<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AcceptTerms;
use App\Filament\Auth\PasswordReset\RequestPasswordReset;
use App\Filament\Facility\Pages\Auth\AccountSettings;
use App\Filament\Facility\Pages\Auth\Login;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\Donors\Pages\ListDonors;
use App\Filament\Facility\Resources\ScarcityThresholds\BsfScarcityThresholdResource;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Filament\RoleSwitchMenu;
use App\Http\Controllers\Facility\ScanController;
use App\Http\Controllers\Facility\SearchController;
use App\Http\Middleware\EnsureActiveRoleIsValid;
use App\Http\Middleware\EnsureFacilityIsActive;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireScarcitySetup;
use App\Http\Middleware\RequireTermsAcceptance;
use App\Http\Middleware\VerifyDeviceTrust;
use App\Livewire\PushPrompt;
use App\Models\BsfVerified;
use App\Services\Push\PushPanel;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Js;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class FacilityPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('facility')
            ->viteTheme('resources/css/filament/facility/theme.css')
            ->path('facility')
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class)
            ->profile(AccountSettings::class)
            ->spa(hasPrefetching: true)
            // Fragment links (#stage-interview, #fi-main-content) must scroll on this page, not navigate: Filament
            // otherwise marks them SPA links and Livewire scrolls to the top and re-renders the default tab.
            ->spaUrlExceptions(['#*'])
            // Filament's header search is left off: nearly every resource opts out of it, so it found one kind of
            // record and read as a search of everything. The lists have their own search and the header's scan window (B71, B160).
            ->globalSearch(false)
            // Simple pages (login and the first-login gates) are focused forms; keep them narrow.
            ->simplePageMaxContentWidth(Width::Small)
            ->colors([
                'primary' => Color::Rose,
            ])
            ->navigationGroups([
                // Everything that happens to a unit after collection.
                NavigationGroup::make()
                    ->label('Blood Units')
                    ->collapsed(),

                NavigationGroup::make()
                    ->label('Blood Requests')
                    ->collapsed(),

                NavigationGroup::make()
                    ->label('Blood drives')
                    ->collapsed(),

                NavigationGroup::make()
                    ->label('Donors')
                    ->collapsed(),

                NavigationGroup::make()
                    ->label('Users')
                    ->collapsed(),

                // The other people the facility names, in lists kept by its administrators: its patients, its physicians and its other personnel.
                NavigationGroup::make()
                    ->label('Other People')
                    ->collapsed(),

                NavigationGroup::make()
                    ->label('Audit & Compliance')
                    ->collapsed(),
            ])
            // Kept immediately after ->colors() on all three panels, and
            // identical across them, so a tab always shows the Aima Ormoc mark
            // rather than Filament's default. The base layout only emits a
            // <link rel="icon"> at all when getFavicon() is non-empty, so
            // omitting this silently reverts the tab to the Laravel logo.
            ->favicon(asset('images/brand/aima-logo.png'))
            ->assets([
                // The path is required: filament:upgrade copies from it and crashes on null. Filament serves
                // {assets_path}/js/app/{id}.js, which is this same file,
                // so these live in public/js/app/ (see session-expiry.js beside
                // it) rather than under resources/js.
                Js::make('session-expiry', public_path('js/app/session-expiry.js')),
                // R3.6 pin picker; Leaflet itself is loaded lazily by this script.
                Js::make('location-picker', public_path('js/app/location-picker.js')),
                // R4.1 tells staff a measurement is outside its limit as they leave the box.
                Js::make('vitals-validate', public_path('js/app/vitals-validate.js')),
                // R1.16 registration wizard (shared with the admin panel).
                Js::make('address-cascade', public_path('js/app/address-cascade.js')),
                Js::make('contact-input', public_path('js/app/contact-input.js')),
                Js::make('network-stock', public_path('js/app/network-stock.js')),
                // R8.3: the header search.
                Js::make('universal-search', public_path('js/app/universal-search.js')),
                Js::make('name-suffix', public_path('js/app/name-suffix.js')),
                // R1.1, R3.8, R5.1 a person's name is written in capitals when the field is left.
                Js::make('name-case', public_path('js/app/name-case.js')),
                // R8.2 prints the blood unit label through the browser's print dialog.
                Js::make('print-label', public_path('js/app/print-label.js')),
                // R7.8 prints a report through the browser's print dialog.
                Js::make('print-report', public_path('js/app/print-report.js')),
                // R6.1 (B178): turns push on for this browser, from the banner and Account Settings.
                Js::make('web-push', public_path('js/app/web-push.js')),
            ])
            // R6.1 (B178): the banner that asks, once per sign-in, whether to be told of new notifications on this browser. Not on
            // Account Settings, which has the same choice in full.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => PushPrompt::hook(PushPanel::Facility, 'filament.facility.auth.profile'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.hooks.disabled-buttons')->render())
            // B168: the header search: a box with the / key, before the Scan button. Plain markup; what is typed goes to the Search route below.
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, fn (): string => view('filament.hooks.universal-search-bar')->render())
            // B160: the one scan window: a button before the notifications, and the window with the , key at the end of the page. Plain
            // markup, so the key opens the window with nothing sent to the server; its code goes to the Scan route below.
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_AFTER, fn (): string => view('filament.hooks.universal-scan-button')->render())
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.hooks.universal-scan-modal')->render())
            ->authenticatedTenantRoutes(function (): void {
                Route::post('/scan', ScanController::class)->middleware('throttle:120,1')->name('scan');
                Route::post('/search', SearchController::class)->middleware('throttle:120,1')->name('search');
            })
            // On the lists that show a plain value as a grey badge, the badge is as dark as the rest of the row.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => view('filament.hooks.neutral-badges')->render(), scopes: [ListBloodUnits::class, ListDonationAttempts::class, ListDonors::class])
            // The blood type is the same rounded tile on the lists that show it.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => view('filament.hooks.type-tile')->render(), scopes: [ListBloodUnits::class, ListBloodRequests::class, ListNetworkBloodRequests::class, ListDonationAttempts::class, ListDonors::class])
            ->brandName('Aima Ormoc')
            ->brandLogo(fn () => Filament::auth()->check() ? view('filament.brand') : null)
            ->brandLogoHeight('2rem')
            ->sidebarCollapsibleOnDesktop()
            ->unsavedChangesAlerts()
            ->databaseNotifications(livewireComponent: CustomDatabaseNotifications::class)
            ->userMenuItems(RoleSwitchMenu::items())
            ->authGuard('facility')
            ->tenant(
                model: BsfVerified::class,
                slugAttribute: 'slug',
                ownershipRelationship: 'bsfVerified',
            )
            ->tenantSwitcher(false)
            ->tenantProfile(EditFacilityProfile::class)
            ->tenantMenuItems([
                'unverifiedFacilities' => fn (Action $action): Action => $action
                    ->name('unverifiedFacilities')
                    ->label('Unverified facilities')
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->url(fn (): string => FacilityUnverifiedResource::getUrl('index'))
                    ->visible(fn (): bool => FacilityUnverifiedResource::canViewAny()),
                'scarcityThresholds' => fn (Action $action): Action => $action
                    ->name('scarcityThresholds')
                    ->label('Scarcity thresholds')
                    ->icon(Heroicon::OutlinedChartBar)
                    ->url(fn (): string => BsfScarcityThresholdResource::getUrl('index'))
                    ->visible(fn (): bool => BsfScarcityThresholdResource::canViewAny()),
                'register' => fn (Action $action): Action => $action->hidden(),
            ])
            ->pages([
                AcceptTerms::class,
            ])
            ->discoverResources(in: app_path('Filament/Facility/Resources'), for: 'App\Filament\Facility\Resources')
            ->discoverPages(in: app_path('Filament/Facility/Pages'), for: 'App\Filament\Facility\Pages')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                EnsureActiveRoleIsValid::class,
                Authenticate::class,
                VerifyDeviceTrust::class,
                RequireTermsAcceptance::class,
                RequirePasswordChange::class,
            ], isPersistent: true)
            ->tenantMiddleware([
                EnsureFacilityIsActive::class,
                RequireScarcitySetup::class,
            ], isPersistent: true);
    }
}
