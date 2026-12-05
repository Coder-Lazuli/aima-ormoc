<?php

namespace App\Services\Auth;

use Illuminate\Auth\AuthManager;
use Illuminate\Http\RedirectResponse;

class RoleSessionManager
{
    private const ACTIVE_ROLE = 'active_role';

    private const PERMISSION_FINGERPRINT = 'active_role_permission_fingerprint';

    public function __construct(
        private readonly AuthManager $auth,
    ) {}

    public function activate(RoleOption $option): bool
    {
        $permissionTierChanged = session(self::ACTIVE_ROLE) === $option->context->value
            && session(self::PERMISSION_FINGERPRINT) !== null
            && session(self::PERMISSION_FINGERPRINT) !== $option->permissionFingerprint;

        if ($permissionTierChanged) {
            $this->forget();
        }

        session()->put(self::ACTIVE_ROLE, $option->context->value);
        session()->put(self::PERMISSION_FINGERPRINT, $option->permissionFingerprint);

        return $permissionTierChanged;
    }

    public function forget(): void
    {
        session()->forget([
            self::ACTIVE_ROLE,
            self::PERMISSION_FINGERPRINT,
        ]);
    }

    public function terminate(
        string $guard,
        string $loginUrl,
    ): RedirectResponse {
        $this->forget();
        $this->auth->guard($guard)->logout();

        session()->invalidate();
        session()->regenerateToken();

        return redirect()->to($loginUrl);
    }
}
