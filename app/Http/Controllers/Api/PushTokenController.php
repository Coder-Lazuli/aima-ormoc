<?php

namespace App\Http\Controllers\Api;

use App\Actions\RegisterPushTokenAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\RegisterPushTokenRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushTokenController extends Controller
{
    public function __construct(private readonly RegisterPushTokenAction $tokens) {}

    /**
     * Tell the server where to push for this phone (R6.1).
     *
     * Send it after signing in and whenever Firebase gives the app a new token; the new one replaces the one before. A
     * push carries only "you have a new notification" and the notification's id.
     */
    public function store(RegisterPushTokenRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->tokens->register($user, (string) $request->header('X-Device-Id'), $request->validated('token'));

        return response()->json(['message' => 'Push notifications are on for this device.']);
    }

    /**
     * Stop pushing to this phone (R6.1).
     *
     * Signing out and revoking the device do this too, so the app need not ask first.
     */
    public function destroy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->tokens->forget($user, (string) $request->header('X-Device-Id'));

        return response()->json(['message' => 'Push notifications are off for this device.']);
    }
}
