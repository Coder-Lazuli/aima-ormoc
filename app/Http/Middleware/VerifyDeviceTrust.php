<?php

namespace App\Http\Middleware;

use App\Services\Auth\RoleSessionManager;
use App\Services\Device\DeviceTrustService;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * R1.6-e — continuous device-trust verification.
 *
 * Registered last in both Filament panels' authMiddleware group and, being
 * persistent, also runs on Livewire update requests (SPA navigation). A
 * request carrying no device_id cookie, or one whose device is not marked
 * trusted, is treated as coming from an untrusted device: the session is
 * invalidated and the request is sent back into the login flow, which
 * re-runs the two-step challenge. DeviceTrustService caches each verdict
 * for a few minutes, so trust changes take effect within one cache window.
 */
class VerifyDeviceTrust
{
    public function handle(Request $request, Closure $next, ?string $guard = null): Response
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        $guard ??= $panel->getAuthGuard();

        $user = Auth::guard($guard)->user();

        if ($user === null) {
            return $next($request);
        }

        $deviceId = (string) $request->cookie('device_id', '');

        if (app(DeviceTrustService::class)->isTrusted($user, $deviceId)) {
            return $next($request);
        }

        return app(RoleSessionManager::class)->terminate($guard, $panel->getLoginUrl() ?? '/');
    }
}
