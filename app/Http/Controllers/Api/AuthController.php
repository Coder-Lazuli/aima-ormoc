<?php

namespace App\Http\Controllers\Api;

use App\Actions\AcceptTermsAction;
use App\Actions\RegisterPushTokenAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\VerifyLoginRequest;
use App\Http\Resources\Api\AuthSessionResource;
use App\Http\Resources\Api\DonorUserResource;
use App\Http\Resources\Api\LoginChallengeResource;
use App\Models\Contact;
use App\Models\User;
use App\Services\Auth\LoginChallengeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Every failed credential check takes this long (microseconds), so timing does not say which part failed. */
    private const CREDENTIAL_CHECK_MICROSECONDS = 200_000;

    /**
     * Authenticate donor user and issue an API access token.
     *
     * Returns the session when the device is trusted and the login contact verified. Otherwise a code is sent
     * and a challenge is returned, to be completed through `/auth/verify` (R1.6, R1.7).
     *
     * @unauthenticated
     */
    public function login(LoginRequest $request): AuthSessionResource|LoginChallengeResource|JsonResponse
    {
        $email = mb_strtolower(trim($request->string('email')->toString()));
        $password = $request->string('password')->toString();
        $deviceId = $request->string('device_id')->toString();

        // An unknown email and a wrong password take the same time and give the same answer (D.2).
        [$user, $contact] = app(Timebox::class)->call(function (Timebox $timebox) use ($email, $password): array {
            $contact = Contact::query()
                ->whereRaw('LOWER(contact) = ?', [$email])
                ->where('kind', 'EMAIL')
                ->first();

            $user = $contact?->claiming_user_id === null ? null : User::query()->find($contact->claiming_user_id);

            if ($user === null || ! Hash::check($password, $user->password)) {
                return [null, null];
            }

            $timebox->returnEarly();

            return [$user, $contact];
        }, self::CREDENTIAL_CHECK_MICROSECONDS);

        if ($user === null) {
            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        // R2.1: an active or a deactivated donor account signs in; a deactivated one is then held to reactivating.
        if (! $user->donorAccount?->canSignIn()) {
            return response()->json([
                'message' => 'Account is inactive, suspended, or does not have donor privileges.',
            ], 403);
        }

        try {
            if (app(LoginChallengeService::class)->resolveChallenge($user, $contact, $deviceId)) {
                $tempToken = Str::random(64);
                Cache::put(
                    "api-login-challenge:{$tempToken}",
                    ['user_id' => $user->id, 'contact_id' => $contact->id, 'device_id' => $deviceId],
                    now()->addMinutes(LoginChallengeService::DEFAULT_TTL_MINUTES),
                );

                return new LoginChallengeResource($tempToken);
            }
        } catch (ValidationException $exception) {
            // Includes CodeNotSent (B72): the code is taken back, so the person can ask again at once.
            return response()->json([
                'message' => 'Unable to issue a verification code.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return $this->session($user, $deviceId);
    }

    /**
     * Verify a mobile login challenge and issue a device-bound access token.
     *
     * @unauthenticated
     */
    public function verify(VerifyLoginRequest $request): AuthSessionResource|JsonResponse
    {
        $tempToken = $request->string('temp_token')->toString();
        $challenge = Cache::get("api-login-challenge:{$tempToken}");
        $deviceId = $request->string('device_id')->toString();

        if (! is_array($challenge) || $challenge['device_id'] !== $deviceId) {
            return response()->json([
                'message' => 'This verification request has expired. Please sign in again.',
            ], 422);
        }

        $user = User::query()->find($challenge['user_id']);
        $contact = Contact::query()->find($challenge['contact_id']);

        if (! $user || ! $contact || ! $user->donorAccount?->canSignIn()) {
            Cache::forget("api-login-challenge:{$tempToken}");

            return response()->json(['message' => 'This account can no longer sign in.'], 403);
        }

        try {
            app(LoginChallengeService::class)->verifyChallenge(
                $user,
                $contact,
                $deviceId,
                $request->string('code')->toString(),
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => 'The verification code is invalid or expired.',
                'errors' => ['code' => [head($exception->errors()['data.otpChallenge.otp'] ?? ['The code is invalid.'])]],
            ], 422);
        }

        Cache::forget("api-login-challenge:{$tempToken}");

        return $this->session($user, $deviceId);
    }

    /**
     * Get the authenticated donor's profile and account status.
     */
    public function me(Request $request): DonorUserResource
    {
        return new DonorUserResource($request->user());
    }

    /**
     * Invalidate the current session token.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        // R6.1: a phone that signs out is not pushed to again.
        if ($token?->device_id !== null) {
            app(RegisterPushTokenAction::class)->forget($request->user(), $token->device_id);
        }

        $token?->delete();

        return response()->json([
            'message' => 'Successfully signed out.',
        ]);
    }

    /**
     * Record acceptance of the Terms and Conditions (R1.15). Accepting twice records it once.
     */
    public function acceptTerms(Request $request): DonorUserResource
    {
        /** @var User $user */
        $user = $request->user();
        app(AcceptTermsAction::class)->handle($user);

        return new DonorUserResource($user->fresh());
    }

    private function session(User $user, string $deviceId): AuthSessionResource
    {
        return AuthSessionResource::issueFor($user, $deviceId);
    }
}
