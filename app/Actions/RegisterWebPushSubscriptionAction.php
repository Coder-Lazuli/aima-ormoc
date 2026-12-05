<?php

namespace App\Actions;

use App\Models\User;
use App\Models\UserWebPushSubscription;
use App\Services\Push\PushPanel;
use App\Services\Push\WebPushEndpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R6.1 (B176, B178): records where to push for the browser a person turned push on in, for one panel. One subscription per browser
 * and panel, replaced when the browser subscribes again. The push service's address is a browser's, and a browser belongs to whoever
 * last signed in on it: the address is taken from any other person that held it, so the person before is never pushed to there. The
 * browser's panels share one address, so a new one is given to all of the person's rows for that browser.
 *
 * The address must be one of the push services' own (WebPushEndpoint), because the server posts to it.
 */
class RegisterWebPushSubscriptionAction
{
    /**
     * @param  array<string, mixed>  $subscription  what the browser's `PushSubscription.toJSON()` gives
     *
     * @throws ValidationException
     */
    public function register(User $user, string $deviceId, array $subscription, PushPanel $panel): UserWebPushSubscription
    {
        $data = Validator::make($subscription, [
            'endpoint' => ['required', 'string', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'max:128'],
            'keys.auth' => ['required', 'string', 'max:64'],
        ])->validate();

        if ($deviceId === '') {
            throw ValidationException::withMessages(['subscription' => 'This browser cannot be identified.']);
        }

        if (! WebPushEndpoint::isAllowed($data['endpoint'])) {
            throw ValidationException::withMessages(['endpoint' => 'This browser\'s push service is not one this site can use.']);
        }

        $hash = hash('sha256', $data['endpoint']);
        $browser = [
            'endpoint' => $data['endpoint'],
            'endpoint_hash' => $hash,
            'p256dh' => $data['keys']['p256dh'],
            'auth' => $data['keys']['auth'],
        ];

        return DB::transaction(function () use ($user, $deviceId, $panel, $browser, $hash): UserWebPushSubscription {
            UserWebPushSubscription::query()->where('endpoint_hash', $hash)
                ->where(fn ($other) => $other->where('user_id', '!=', $user->id)->orWhere('device_id', '!=', $deviceId))
                ->delete();

            // The browser has one address, so the person's other panels in it follow it when it changes.
            UserWebPushSubscription::query()->where('user_id', $user->id)->where('device_id', $deviceId)->update($browser);

            $row = UserWebPushSubscription::query()->firstOrNew(['user_id' => $user->id, 'device_id' => $deviceId, 'panel' => $panel]);
            $row->fill($browser);
            $row->last_seen_at = now();
            $row->save();

            return $row;
        });
    }

    /**
     * The person turned push off in this browser for a panel, or signed out of it; or, with no panel, revoked the browser: nothing
     * more is pushed to it there.
     *
     * @return bool whether the person still has another panel on in this browser, so the browser's own subscription is still needed
     */
    public function forget(User $user, string $deviceId, ?PushPanel $panel = null): bool
    {
        if ($deviceId === '') {
            return false;
        }

        UserWebPushSubscription::query()->where('user_id', $user->id)->where('device_id', $deviceId)
            ->when($panel !== null, fn ($rows) => $rows->where('panel', $panel))
            ->delete();

        return UserWebPushSubscription::query()->where('user_id', $user->id)->where('device_id', $deviceId)->exists();
    }

    public function has(User $user, string $deviceId, PushPanel $panel): bool
    {
        return $deviceId !== '' && UserWebPushSubscription::query()->where('user_id', $user->id)->where('device_id', $deviceId)->where('panel', $panel)->exists();
    }
}
