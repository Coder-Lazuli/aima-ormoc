<?php

namespace App\Http\Middleware;

use App\Enums\BsfStatus;
use App\Models\BsfVerified;
use App\Services\Auth\RoleSessionManager;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFacilityIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof BsfVerified || $tenant->status !== BsfStatus::Active) {
            return app(RoleSessionManager::class)->terminate(
                'facility',
                route('filament.facility.auth.login'),
            );
        }

        return $next($request);
    }
}
