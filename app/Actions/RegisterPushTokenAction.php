<?php

namespace App\Actions;

use App\Models\User;
use App\Models\UserPushToken;
use Illuminate\Support\Facades\DB;

/**
 * R6.1: records where to push for the phone a donor is signed in on. One token per trusted device, replaced when the
 * phone sends a new one. A token is a phone's address, and a phone belongs to whoever last signed in on it: the token
 * is taken from any other donor or device that held it, so the earlier donor is never pushed to on that phone.
 */
class RegisterPushTokenAction
{
    public function register(User $user, string $deviceId, string $token): void
    {
        DB::transaction(function () use ($user, $deviceId, $token): void {
            UserPushToken::query()->where('token', $token)
                ->where(fn ($other) => $other->where('user_id', '!=', $user->id)->orWhere('device_id', '!=', $deviceId))
                ->delete();

            $row = UserPushToken::query()->firstOrNew(['user_id' => $user->id, 'device_id' => $deviceId]);
            $row->token = $token;
            $row->last_seen_at = now();
            $row->save();
        });
    }

    /** The phone signed out, was revoked, or the donor turned pushes off: nothing more is pushed to it. */
    public function forget(User $user, string $deviceId): void
    {
        $user->pushTokens()->where('device_id', $deviceId)->delete();
    }
}
