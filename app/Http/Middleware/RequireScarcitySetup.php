<?php

namespace App\Http\Middleware;

use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\ScarcityThresholds\BsfScarcityThresholdResource;
use App\Models\BsfVerified;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R5.4 — holds a facility's administrator at the scarcity thresholds page until
 * the facility has been set up once.
 *
 * A new or seeded facility starts with `scarcity_configured` off. Its first
 * administrator to sign in is sent to review the thresholds and the public
 * settings and confirm them. This is a tenant middleware, so it runs after the
 * auth middleware: device trust, terms acceptance and a forced password change
 * all come first, as they should for a first login. While terms or a password
 * change are still pending this middleware stands aside entirely.
 *
 * Only an active ADMINISTRATOR of the tenant is held; staff cannot change the
 * configuration, so there is nothing for them to complete. The configuration
 * page itself and logout are exempt, so the gate cannot trap anyone.
 */
class RequireScarcitySetup
{
    /**
     * @var list<string>
     */
    protected const LOGOUT_ROUTES = [
        'filament.facility.auth.logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();
        $user = Filament::auth()->user();
        $staff = $user?->bsfStaffAccount;

        // The earlier gates own the user until they are satisfied. The terms page
        // is a tenant route, so this middleware does run on it: holding someone
        // there would send them to the scarcity page, whose terms gate sends them
        // straight back, and the browser loops. Let those gates finish first.
        if ($user !== null && (! (bool) $user->termsconditions_consented || (bool) $user->require_pw_change)) {
            return $next($request);
        }

        if (
            ! $tenant instanceof BsfVerified
            || $tenant->scarcity_configured
            || $staff === null
            || ! $staff->isActive()
            || $staff->role !== BsfStaffRole::Administrator->value
            || (int) $staff->bsf_verified_id !== (int) $tenant->getKey()
        ) {
            return $next($request);
        }

        if ($request->routeIs(self::LOGOUT_ROUTES)) {
            return $next($request);
        }

        // Compared as a path suffix, like the terms gate: Livewire re-applies
        // persistent middleware against the page's original URL, so the
        // configuration page's own updates (Save, Public settings) pass too.
        $slug = BsfScarcityThresholdResource::getSlug();

        if (str(trim($request->path(), '/'))->endsWith($slug)) {
            return $next($request);
        }

        return redirect()->to(BsfScarcityThresholdResource::getUrl('index', tenant: $tenant));
    }
}
