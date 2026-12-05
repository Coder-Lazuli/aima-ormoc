<?php

namespace App\Services\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Whether the person acting really knows their current password, before an action that is hard to take back (leaving
 * donor access, blocking their own profile). Failed guesses are counted per person and per action, five a minute, so
 * a stolen session cannot guess the password. Shared by the panels' confirmation modals and the donor API; the same
 * action prefix means the two count together.
 */
class CurrentPasswordCheck
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    /**
     * @return string|null the reason the password is refused, or null when it is the person's current password
     */
    public function failure(Authenticatable $user, mixed $password, string $limiterPrefix): ?string
    {
        $key = $limiterPrefix.':'.$user->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            return "Too many password attempts. Try again in {$seconds} seconds.";
        }

        if (! is_string($password) || ! Hash::check($password, (string) $user->getAuthPassword())) {
            RateLimiter::hit($key, self::DECAY_SECONDS);

            return __('validation.current_password');
        }

        return null;
    }
}
