<?php

namespace App\Http\Middleware;

use App\Enums\BsfStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\RoleContext;
use App\Models\BsfVerified;
use App\Services\Auth\RoleAccountResolver;
use App\Services\Auth\RoleSessionManager;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveRoleIsValid
{
    public function __construct(
        private readonly RoleAccountResolver $roles,
        private readonly RoleSessionManager $sessions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $context = RoleContext::fromPanel($panel->getId());

        if ($context === null) {
            return $next($request);
        }

        $guard = $panel->getAuthGuard();
        $user = Auth::guard($guard)->user();

        if ($user === null) {
            return $next($request);
        }

        $option = $this->roles->optionFor($user, $context);

        // A self-deactivated donor is held on the reactivation page by its own gate.
        if ($option === null && $context === RoleContext::Donor && $user->donorAccount?->active_status === DonorAccountStatus::Deactivated) {
            return $next($request);
        }

        // A facility that is no longer active is not a place to work in. Left to the tenant middleware this never
        // runs: Filament refuses the request with a 403 first, and the staff member would be stuck on that page.
        $facilityInactive = $option?->tenant instanceof BsfVerified && $option->tenant->status !== BsfStatus::Active;

        if ($option === null || $facilityInactive) {
            return $this->sessions->terminate(
                $guard,
                $panel->getLoginUrl() ?? '/',
            );
        }

        if ($this->sessions->activate($option)) {
            return redirect()->to($panel->getUrl($option->tenant));
        }

        // An address inside another facility (an old link, a tab left open before the data was reset) is not an
        // error to explain: the person is taken to their own facility's home page.
        if ($option->tenant !== null && $request->isMethodSafe() && $this->namesAnotherFacility($request, $option->tenant)) {
            return redirect()->to($panel->getUrl($option->tenant));
        }

        return $next($request);
    }

    private function namesAnotherFacility(Request $request, BsfVerified $own): bool
    {
        $named = $request->route()?->parameter('tenant');

        if ($named instanceof Model) {
            $named = $named->getRouteKey();
        }

        return is_string($named) && $named !== (string) $own->getRouteKey();
    }
}
