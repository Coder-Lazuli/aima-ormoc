<?php

namespace App\Http\Middleware;

use App\Enums\DonorAccountStatus;
use App\Filament\Donor\Pages\ReactivateAccount;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R2.1: a donor who deactivated their own account can sign in, but is held on the
 * reactivation page until they confirm reactivating it or sign out. Nothing is
 * reactivated silently by signing in. A suspended donor never gets this far: the
 * donor sign-in refuses them.
 *
 * Runs before the Terms and password gates, since an account that is not active
 * should not be asked to clear them first. The logout route is exempt so the gate
 * never traps anyone in a session.
 */
class RequireDonorReactivation
{
    /**
     * @var list<string>
     */
    protected const EXEMPT_ROUTES = [
        'filament.donor.auth.logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Filament::auth();
        $account = $guard->check() ? $guard->user()?->donorAccount : null;

        if ($account === null || $account->active_status !== DonorAccountStatus::Deactivated) {
            return $next($request);
        }

        if ($request->routeIs(self::EXEMPT_ROUTES) || str($request->path())->endsWith(ReactivateAccount::SLUG)) {
            return $next($request);
        }

        return redirect()->to(ReactivateAccount::getUrl(panel: 'donor'));
    }
}
