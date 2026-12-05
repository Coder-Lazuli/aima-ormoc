<?php

namespace App\Http\Middleware;

use App\Filament\Donor\Pages\ReactivateAccount;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Belt-and-suspenders middleware that redirects authenticated users with
 * require_pw_change=true to the panel profile page (R1.8).
 *
 * The primary redirect is handled by RequirePasswordChangeLoginResponse; this
 * middleware catches direct navigation to other pages while the flag is still
 * set. The profile route, the terms-acceptance page and the donor reactivation
 * page are exempt to prevent redirect loops (terms and reactivation both run
 * before this gate and hold the user on their own screen).
 *
 * The logout route is exempt as well. Every panel route runs this middleware,
 * including POST /{panel}/logout, so without the exemption the gate redirected
 * that POST straight back to the profile page: LogoutController was never
 * reached, the session stayed alive, and the user could not sign out at all
 * while the forced-change flag was set. A forced change must never be able to
 * trap someone in a session they are not permitted to end.
 */
class RequirePasswordChange
{
    /**
     * Route names Filament registers for each panel's logout endpoint.
     *
     * Matched by name rather than by path segment so the check stays correct
     * on the tenant-aware facility panel, where routes are nested under
     * `/{tenant}` and a path comparison would not hold.
     *
     * @var list<string>
     */
    protected const LOGOUT_ROUTES = [
        'filament.admin.auth.logout',
        'filament.facility.auth.logout',
        'filament.donor.auth.logout',
    ];

    protected function isLogout(Request $request): bool
    {
        return $request->routeIs(static::LOGOUT_ROUTES);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $guard = Filament::auth();

        if ($guard->check() && (bool) $guard->user()->require_pw_change) {
            if ($this->isLogout($request)) {
                return $next($request);
            }

            $profilePage = $panel->getProfilePage();

            if ($profilePage !== null) {
                $profilePath = trim($panel->getPath().'/'.$profilePage::getSlug($panel), '/');
                $currentPath = trim($request->path(), '/');

                // The terms path is compared as a suffix, not as an exact
                // "{panel}/accept-terms" string. On the facility panel the
                // acceptance page is a tenant-scoped panel Page, so its real path
                // is "facility/{tenant}/accept-terms" and an exact comparison
                // never matches. When it failed to match, this middleware sent
                // the user from the terms screen to the profile screen, whose
                // path is not the terms path either, so RequireTermsAcceptance
                // sent them straight back — the two gates bounced the browser
                // between each other until it gave up.
                //
                // The donor reactivation page belongs in the same exemption set,
                // for the same reason. RequireDonorReactivation runs first and
                // holds a self-deactivated donor on that page; redirecting them
                // off it to the profile screen bounced straight back and gave a
                // plain page load ERR_TOO_MANY_REDIRECTS.
                $isTermsPath = str($currentPath)->endsWith(RequireTermsAcceptance::SLUG);
                $isReactivationPath = str($currentPath)->endsWith(ReactivateAccount::SLUG);

                if ($currentPath !== $profilePath && ! $isTermsPath && ! $isReactivationPath) {
                    return redirect()->to((string) Filament::getProfileUrl());
                }
            }
        }

        return $next($request);
    }
}
