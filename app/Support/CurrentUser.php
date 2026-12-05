<?php

namespace App\Support;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;

/**
 * Resolves the acting user across both Filament panels.
 *
 * Each panel authenticates on its own guard (`admin` and `facility`), while
 * `auth()` reads the default `web` guard. On a facility request the default
 * guard has no user, so `auth()->id()` is null — and a `created_by`/
 * `updated_by` column that is NOT NULL then fails the save.
 *
 * This is the same trap `.ai/rules/app-auth.md` records for the login
 * response: resolve through `Filament::auth()`, never `auth()` alone.
 */
class CurrentUser
{
    public static function resolve(): ?User
    {
        return Filament::auth()->user() ?? auth()->user();
    }

    /**
     * The signed-in user, whichever role guard holds the session.
     *
     * For callers that run before or outside the PanelRegistry — panel
     * providers building their config, and the Inertia middleware — so Filament's
     * facade is off limits. Walks every role guard instead of the default `web`
     * one, because a person may hold several role accounts at once, each on its
     * own guard, so `web` alone does not describe "is anybody signed in".
     */
    public static function onAnyGuard(): ?User
    {
        foreach (['web', 'facility', 'donor'] as $guard) {
            $user = Auth::guard($guard)->user();

            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    public static function id(): ?int
    {
        return self::resolve()?->getKey();
    }
}
