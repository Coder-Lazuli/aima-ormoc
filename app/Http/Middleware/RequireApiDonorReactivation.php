<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R2.1 on the donor API: a donor who deactivated their own access signs in, and is then held to confirming the
 * reactivation, as RequireDonorReactivation holds them on the web. The session, signing out and the reactivation
 * itself stay open; everything else answers 403 `donor_reactivation_required` until they confirm.
 */
class RequireApiDonorReactivation
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->donorAccount?->isDeactivated()) {
            return response()->json([
                'message' => 'Donor access is deactivated. Confirm reactivation to continue.',
                'code' => 'donor_reactivation_required',
            ], 403);
        }

        return $next($request);
    }
}
