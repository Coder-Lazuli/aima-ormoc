<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

class ThrottleDonorRequests
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('filament.donor.auth.logout') || $request->user('donor') === null) {
            return $next($request);
        }

        return app(ThrottleRequests::class)->handle($request, $next, 'donor-interactions');
    }
}
