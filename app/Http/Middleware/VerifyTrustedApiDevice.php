<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyTrustedApiDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $deviceId = $request->header('X-Device-Id');
        $tokenDeviceId = $token?->device_id;

        if (! $user instanceof User || ! $user->donorAccount?->canSignIn()) {
            $token?->delete();

            return response()->json([
                'message' => 'This donor account is no longer active.',
                'code' => 'donor_account_inactive',
            ], 401);
        }

        if (
            ! is_string($deviceId)
            || $deviceId === ''
            || $tokenDeviceId !== $deviceId
            || ! app(DeviceTrustService::class)->isTrusted($user, $deviceId)
        ) {
            $token?->delete();

            return response()->json([
                'message' => 'This device is no longer trusted. Please sign in again.',
                'code' => 'device_not_trusted',
            ], 401);
        }

        return $next($request);
    }
}
