<?php

namespace App\Http\Middleware;

use App\Filament\Auth\AcceptTerms;
use App\Filament\Donor\Pages\ReactivateAccount;
use App\Models\BsfVerified;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates authenticated panel users who have not yet accepted the Terms and
 * Conditions (users.termsconditions_consented = false).
 *
 * Runs before RequirePasswordChange so first-login order is:
 * terms acceptance -> forced password change -> panel.
 * Any request whose path ends with the terms slug is exempt to prevent
 * redirect loops (avoids generating panel URLs with tenant params).
 *
 * The donor reactivation page is exempt too, and not only because it is a
 * gate of its own. RequireDonorReactivation runs ahead of this one and sends a
 * self-deactivated donor to that page, so without the exemption the two gates
 * ping-ponged: reactivation bounced the donor here, this gate bounced them
 * back, and a plain page load ended in ERR_TOO_MANY_REDIRECTS. Every
 * account-link donor starts in exactly that state — they deactivated themselves,
 * and have not accepted the Terms. The donor finishes reactivation from there and
 * is sent onward to this screen by the ordinary gate.
 *
 * The logout route is exempt too. It runs through this middleware like every
 * other panel route, so without the exemption an unconsented user clicking
 * sign out is redirected back to the acceptance page instead of being logged
 * out. Same reasoning as RequirePasswordChange: a gate must never trap someone
 * in a session they are not permitted to end.
 */
class RequireTermsAcceptance
{
    public const SLUG = 'accept-terms';

    /**
     * @var list<string>
     */
    protected const LOGOUT_ROUTES = [
        'filament.admin.auth.logout',
        'filament.facility.auth.logout',
        'filament.donor.auth.logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Filament::auth();

        if ($guard->check() && ! (bool) $guard->user()->termsconditions_consented) {
            if ($request->routeIs(static::LOGOUT_ROUTES)) {
                return $next($request);
            }

            if (! $this->isGatePage($request)) {
                return redirect()->to($this->termsUrl($request));
            }
        }

        return $next($request);
    }

    /**
     * Whether this request is already one of the pages a donor has to be allowed
     * to reach to clear a gate, so it must not be redirected away from.
     *
     * Compared as a path suffix rather than by route name: the terms page is a
     * tenant-scoped panel Page on the facility panel (facility/{tenant}/
     * accept-terms) and reactivation is donor-only, so neither has one fixed
     * route name or one fixed path across panels.
     */
    protected function isGatePage(Request $request): bool
    {
        return str($request->path())->endsWith([self::SLUG, ReactivateAccount::SLUG]);
    }

    protected function termsUrl(Request $request): string
    {
        $panel = Filament::getCurrentPanel() ?? Filament::getDefaultPanel();

        // On a tenant-aware panel the acceptance page is registered as a panel
        // Page, so its route is tenant-scoped (facility/{tenant}/accept-terms)
        // and cannot be generated without a tenant.
        //
        // Filament::getTenant() cannot be used here: this middleware is declared
        // in authMiddleware, which runs BEFORE IdentifyTenant, so the tenant has
        // not been resolved yet and getTenant() returns null — generating the
        // URL then throws "Missing required parameter for [tenant]".
        //
        // The route parameter is bound at this point, but it is the raw slug
        // string, and getUrl() type-hints a Model. It is therefore only used
        // when it is already a model; a slug is passed through as a route
        // parameter instead, so the generated URL is identical either way.
        $routeTenant = $request->route('tenant');
        $tenant = Filament::getTenant();

        if ($tenant instanceof Model) {
            return AcceptTerms::getUrl(panel: $panel->getId(), tenant: $tenant);
        }

        if (is_string($routeTenant) && filled($routeTenant)) {
            return AcceptTerms::getUrl(panel: $panel->getId(), parameters: ['tenant' => $routeTenant]);
        }

        // Neither the resolved tenant nor a route parameter is available when
        // the gate fires on a NON-tenant facility route — the profile screen is
        // the one that actually occurs: RequirePasswordChange sends an
        // unconsented user to /facility/profile, which has no {tenant} segment,
        // and the terms gate then runs on that same request. The user's own
        // facility is the tenant to use, since a BSF staff account belongs to
        // exactly one facility.
        $staffTenant = Filament::auth()->user()?->bsfStaffAccount?->bsfVerified;

        if ($staffTenant instanceof BsfVerified) {
            return AcceptTerms::getUrl(panel: $panel->getId(), tenant: $staffTenant);
        }

        return AcceptTerms::getUrl(panel: $panel->getId());
    }
}
