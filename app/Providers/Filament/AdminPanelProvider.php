<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AcceptTerms;
use App\Filament\Auth\PasswordReset\RequestPasswordReset;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Filament\Pages\Auth\AccountSettings;
use App\Filament\Pages\Auth\Login;
use App\Filament\RoleSwitchMenu;
use App\Http\Controllers\Admin\SearchController;
use App\Http\Middleware\EnsureActiveRoleIsValid;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTermsAcceptance;
use App\Http\Middleware\VerifyDeviceTrust;
use App\Livewire\PushPrompt;
use App\Services\Push\PushPanel;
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
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->path('admin')
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class)
            ->profile(AccountSettings::class)
            ->spa(hasPrefetching: true)
            // Filament's own header search is left off: nearly every resource opts out of it, so it found one kind of
            // record and read as a search of everything. The panel's own search (R8.3, B168) takes its place.
            ->globalSearch(false)
            // Simple pages (login and the first-login gates) are focused forms; keep them narrow.
            ->simplePageMaxContentWidth(Width::Small)
            ->colors([
                'primary' => Color::Rose,
            ])
            ->navigationGroups([
                NavigationGroup::make()
                    ->label('Users')
                    ->collapsed(),

                NavigationGroup::make()
                    ->label('Blood Service Facilities')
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
                // R1.16 cascading address dropdowns on the Add User wizard.
                Js::make('address-cascade', public_path('js/app/address-cascade.js')),
                // R1.16 contact input: email or PH mobile, validated and formatted client-side.
                Js::make('contact-input', public_path('js/app/contact-input.js')),
                // R1.1 name suffix spelling (Jr. -> II) on the Add User wizard.
                Js::make('name-suffix', public_path('js/app/name-suffix.js')),
                // R1.1, R3.8, R5.1 a person's name is written in capitals when the field is left.
                Js::make('name-case', public_path('js/app/name-case.js')),
                // R7.9 prints a report through the browser's print dialog.
                Js::make('print-report', public_path('js/app/print-report.js')),
                // R8.3: the header search.
                Js::make('universal-search', public_path('js/app/universal-search.js')),
                // R6.1 (B178): turns push on for this browser, from the banner and Account Settings.
                Js::make('web-push', public_path('js/app/web-push.js')),
            ])
            // R6.1 (B178): the banner that asks, once per sign-in, whether to be told of new notifications on this browser. Not on
            // Account Settings, which has the same choice in full.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => PushPrompt::hook(PushPanel::Admin, 'filament.admin.auth.profile'))
            // B168: the header search: a box with the / key, over the people who hold an account and the facilities. What is typed goes to
            // the Search route below.
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, fn (): string => view('filament.hooks.admin-search-bar')->render())
            ->authenticatedRoutes(function (): void {
                Route::post('/search', SearchController::class)->middleware('throttle:120,1')->name('search');
            })
            ->brandName('Aima Ormoc')
            ->brandLogo(fn () => Filament::auth()->check() ? view('filament.brand') : null)
            ->brandLogoHeight('2rem')
            ->sidebarCollapsibleOnDesktop()
            ->unsavedChangesAlerts()
            ->databaseNotifications(livewireComponent: CustomDatabaseNotifications::class)
            ->userMenuItems(RoleSwitchMenu::items())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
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
            ->pages([
                AcceptTerms::class,
            ]);
    }
}
