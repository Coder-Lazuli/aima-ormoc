<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AcceptTerms;
use App\Filament\Auth\PasswordReset\RequestPasswordReset;
use App\Filament\Donor\Clusters\DonorProfileCluster;
use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Donor\Pages\AccountNotifications;
use App\Filament\Donor\Pages\AddContact;
use App\Filament\Donor\Pages\Auth\AccountSettings;
use App\Filament\Donor\Pages\Auth\Login;
use App\Filament\Donor\Pages\BloodDrives;
use App\Filament\Donor\Pages\DonorProfile\DonorAccess;
use App\Filament\Donor\Pages\DonorProfile\Eligibility;
use App\Filament\Donor\Pages\DonorProfile\History;
use App\Filament\Donor\Pages\DonorProfile\LocationConsent;
use App\Filament\Donor\Pages\DonorProfile\Overview;
use App\Filament\Donor\Pages\Help;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Pages\Notifications;
use App\Filament\Donor\Pages\ReactivateAccount;
use App\Filament\Donor\Resources\DonationVisits\DonationVisitResource;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Filament\RoleSwitchMenu;
use App\Http\Middleware\EnsureActiveRoleIsValid;
use App\Http\Middleware\RequireDonorReactivation;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTermsAcceptance;
use App\Http\Middleware\ThrottleDonorRequests;
use App\Http\Middleware\VerifyDeviceTrust;
use App\Livewire\PushPrompt;
use App\Services\Push\PushPanel;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Js;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Hammadzafar05\MobileBottomNav\MobileBottomNav;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use LaBoiteACode\FilamentDashboardWidgets\FilamentDashboardWidgetsPlugin;

/**
 * The donor panel.
 *
 * Third role panel alongside `admin` and `facility`, on its own `donor` guard.
 * The first-login gates (R1.15 Terms, R1.8 forced password change) and the
 * R1.6/R1.7 device-trust challenge are inherited by composing the same base
 * classes those panels use, so a donor is held to identical requirements rather
 * than a donor-specific variant of them.
 *
 * R4.3's field allow-list is implemented by dedicated donor reads, without
 * exposing clinical Resources through this panel.
 */
class DonorPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        RateLimiter::for('donor-interactions', function (Request $request): array {
            $key = 'donor:'.$request->user('donor')->getAuthIdentifier();

            return [
                Limit::perSecond(20, 10)->by('burst:'.$key),
                Limit::perMinute(120)->by('minute:'.$key),
            ];
        });

        Action::configureUsing(function (Action $action): void {
            if (Filament::getCurrentPanel()?->getId() === 'donor') {
                $action->rateLimit(10);
            }
        });
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('donor')
            ->plugin(FilamentDashboardWidgetsPlugin::make())
            ->plugin(MobileBottomNav::make()->fromNavigation(5))
            ->path('donor')
            ->spa(hasPrefetching: true)
            // Simple pages (login and the first-login gates) are focused forms; keep them narrow.
            ->simplePageMaxContentWidth(Width::Small)
            ->viteTheme('resources/css/filament/donor/theme.css')
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class)
            ->profile(AccountSettings::class, isSimple: false)
            ->homeUrl(fn (): string => Home::getUrl(panel: 'donor'))
            ->colors([
                'primary' => Color::Rose,
            ])
            // Kept identical to the admin and facility panels so a tab shows the
            // Aima Ormoc mark rather than Filament's default. Without this the
            // base layout emits no <link rel="icon"> at all, because it only
            // renders one when getFavicon() is non-empty.
            ->favicon(asset('images/brand/aima-logo.png'))
            ->brandName('Aima Ormoc')
            ->brandLogo(fn () => Filament::auth()->check() ? view('filament.brand') : null)
            ->brandLogoHeight('2rem')
            ->sidebarCollapsibleOnDesktop()
            ->navigationItems([
                NavigationItem::make('History')
                    ->icon(Heroicon::OutlinedClock)
                    ->url(fn (): string => History::getUrl(panel: 'donor'))
                    ->isActiveWhen(fn (): bool => request()->routeIs(History::getRouteName(Filament::getPanel('donor'))))
                    ->sort(5),
            ])
            ->unsavedChangesAlerts()
            ->databaseNotifications(livewireComponent: CustomDatabaseNotifications::class)
            ->userMenuItems([
                ...RoleSwitchMenu::items(fn (): string => AccountContacts::getUrl(panel: 'donor')),
                Action::make('donorHelp')
                    ->label('Help')
                    ->icon(Heroicon::OutlinedQuestionMarkCircle)
                    ->url(fn (): string => Help::getUrl(panel: 'donor'))
                    ->sort(-2),
                Action::make('myDonorProfile')
                    ->label('My donor profile')
                    ->icon(Heroicon::OutlinedIdentification)
                    ->url(fn (): string => Overview::getUrl(panel: 'donor'))
                    ->sort(-3)
                    ->visible(fn (): bool => Filament::auth()->user()?->donorAccount !== null
                        && ! (bool) Filament::auth()->user()?->require_pw_change),
            ])
            ->authGuard('donor')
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
            ->assets([
                Js::make('session-expiry', public_path('js/app/session-expiry.js')),
                Js::make('donor-location-consent', public_path('js/app/donor-location-consent.js')),
                Js::make('web-push', public_path('js/app/web-push.js')),
            ])
            // R6.1 (B176): the banner that asks, once per sign-in, whether to be told of new notifications on this browser. Not on
            // the Notifications settings page, which has the same choice in full.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => PushPrompt::hook(PushPanel::Donor, 'filament.donor.pages.account-notifications'))
            ->authMiddleware([
                ThrottleDonorRequests::class,
                EnsureActiveRoleIsValid::class,
                Authenticate::class,
                VerifyDeviceTrust::class,
                RequireDonorReactivation::class,
                RequireTermsAcceptance::class,
                RequirePasswordChange::class,
            ], isPersistent: true)
            ->pages([
                Home::class,
                BloodDrives::class,
                DonorProfileCluster::class,
                Overview::class,
                Eligibility::class,
                LocationConsent::class,
                DonorAccess::class,
                History::class,
                AccountContacts::class,
                AddContact::class,
                AccountNotifications::class,
                Notifications::class,
                Help::class,
                AcceptTerms::class,
                ReactivateAccount::class,
            ])
            ->resources([
                DonationVisitResource::class,
                OpenRequestResource::class,
            ]);
    }
}
