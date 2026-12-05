<?php

namespace App\Auth\Responses;

use App\Filament\Auth\AcceptTerms;
use App\Models\BsfVerified;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as Responsable;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Livewire\Features\SupportRedirects\Redirector;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Custom login response that enforces the first-login order:
 * terms acceptance (users.termsconditions_consented = false) first,
 * then the forced password change (users.require_pw_change = true, R1.8).
 *
 * auth.profile is panel-scoped and non-tenant on both panels, so no tenant
 * extraction is needed for the password step — this also fixes the
 * /facility/login → tenant='login' misparse the previous implementation had.
 *
 * The terms step IS tenant-sensitive, though. It is registered as a panel Page,
 * so on the facility panel its route is facility/{tenant}/accept-terms, and it
 * cannot be generated at login time: no tenant is resolved yet, because login
 * itself is a non-tenant route and IdentifyTenant runs after authentication.
 * The staff member's own facility is therefore read from their account row,
 * which is the one tenant they are entitled to — a BSF staff account belongs to
 * exactly one facility.
 *
 * The user is read from the panel guard (Filament::auth()) rather than
 * $request->user(): on the facility panel the session authenticates the
 * facility guard, and the request default guard (web) would return null.
 */
class RequirePasswordChangeLoginResponse implements Responsable
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = Filament::auth()->user();
        $panel = Filament::getCurrentPanel() ?? Filament::getDefaultPanel();

        if ($user && ! (bool) $user->termsconditions_consented) {
            return redirect()->to($this->termsUrl($user, $panel));
        }

        if ($user && $user->require_pw_change) {
            return redirect()->to((string) Filament::getProfileUrl());
        }

        $this->forgetUnusableIntendedUrl($user, $panel);

        return redirect()->intended(Filament::getUrl());
    }

    /**
     * Drops the address the person was sent away from when it cannot open for them now.
     *
     * The address is remembered across the sign-in, so one left in a browser (a bookmark, an old tab, a sign-in
     * after the data was reset) can belong to another panel or to another facility than the one just signed in.
     * Following it would end on a page that does not exist for this account, instead of on their own home page.
     */
    protected function forgetUnusableIntendedUrl(?User $user, Panel $panel): void
    {
        $intended = session('url.intended');

        if (! is_string($intended)) {
            return;
        }

        $panelPath = trim($panel->getPath(), '/');
        $path = trim((string) parse_url($intended, PHP_URL_PATH), '/');

        if ($path !== $panelPath && ! str_starts_with($path, $panelPath.'/')) {
            session()->forget('url.intended');

            return;
        }

        if ($user === null || ! $panel->hasTenancy()) {
            return;
        }

        try {
            $route = app('router')->getRoutes()->match(Request::create($intended));
        } catch (HttpException) {
            session()->forget('url.intended');

            return;
        }

        if (! $route->hasParameter('tenant')) {
            return;
        }

        $isOwnFacility = collect($user->getTenants($panel))
            ->contains(fn ($tenant): bool => $tenant->getRouteKey() === $route->parameter('tenant'));

        if (! $isOwnFacility) {
            session()->forget('url.intended');
        }
    }

    /**
     * The terms acceptance URL for the panel the user just signed in to.
     *
     * On a non-tenant panel the route needs no extra parameters. On the
     * facility panel the acceptance page is a tenant-scoped panel Page, so a
     * tenant is required and none is in scope at login time — generating it
     * without one throws "Missing required parameter for [tenant]".
     *
     * The tenant is taken from the signed-in user's own BSF staff account
     * rather than from the request, because there is exactly one facility per
     * staff account and the request has no tenant to offer at this point.
     */
    protected function termsUrl(User $user, Panel $panel): string
    {
        $tenant = $user->bsfStaffAccount?->bsfVerified;

        if ($tenant instanceof BsfVerified) {
            return AcceptTerms::getUrl(panel: $panel->getId(), tenant: $tenant);
        }

        return AcceptTerms::getUrl(panel: $panel->getId());
    }
}
