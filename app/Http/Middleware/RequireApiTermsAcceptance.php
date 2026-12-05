<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R1.15 on the donor API: a donor who has not accepted the Terms is held from every route except the session and
 * the acceptance itself, as the panels hold them at the acceptance screen (RequireTermsAcceptance). The app shows
 * the Terms when it receives `terms_not_accepted`; it carries no rule of its own.
 */
class RequireApiTermsAcceptance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) $request->user()?->termsconditions_consented) {
            return response()->json([
                'message' => 'The Terms and Conditions must be accepted before continuing.',
                'code' => 'terms_not_accepted',
            ], 403);
        }

        return $next($request);
    }
}
