<?php

namespace App\Services\Push;

use Closure;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends a push through Firebase Cloud Messaging's HTTP v1 API (R6.1). Android only. The request is signed with a
 * short-lived access token made from the Firebase service-account key; the token is kept until shortly before it
 * expires, so a burst of notices makes one token request.
 *
 * Each notice has its own `tag`, so a push sent twice (a retry after another phone failed) replaces itself on the phone
 * instead of showing twice, and a `ttl` of a day, so a phone that was off for a week is not buzzed about a reminder
 * that has long passed (the notice stays in the inbox).
 */
final class FcmPushSender implements PushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @param Closure(): string|null $accessToken replaces the service-account sign-in (tests) */
    public function __construct(
        private readonly ?string $projectId,
        private readonly ?string $credentialsPath,
        private readonly ?Closure $accessToken = null,
    ) {}

    public function send(string $token, PushMessage $message): void
    {
        if (blank($this->projectId)) {
            throw new PushNotConfigured('FCM_PROJECT_ID is not set.');
        }

        try {
            $response = Http::timeout(10)
                ->withToken($this->accessToken())
                ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send", ['message' => [
                    'token' => $token,
                    'notification' => ['title' => PushMessage::TITLE, 'body' => PushMessage::BODY],
                    'data' => ['notification_id' => (string) $message->notificationId],
                    'android' => [
                        'priority' => 'HIGH',
                        'ttl' => '86400s',
                        'notification' => ['tag' => "notice-{$message->notificationId}"],
                    ],
                ]]);
        } catch (ConnectionException $exception) {
            throw new PushDeliveryFailed('FCM could not be reached: '.$exception->getMessage(), previous: $exception);
        }

        if ($response->successful()) {
            return;
        }

        if ($this->isUnknownToken($response->json())) {
            throw new PushTokenRejected('FCM does not know this token.');
        }

        throw new PushDeliveryFailed('FCM answered '.$response->status().': '.($response->json('error.status') ?? 'no reason given'));
    }

    /** FCM's "this phone is gone" answers: UNREGISTERED, or a token that is not a registration token at all. */
    private function isUnknownToken(mixed $body): bool
    {
        $error = is_array($body) ? ($body['error'] ?? []) : [];

        foreach ((array) ($error['details'] ?? []) as $detail) {
            if (($detail['errorCode'] ?? null) === 'UNREGISTERED') {
                return true;
            }
        }

        return ($error['status'] ?? null) === 'NOT_FOUND'
            || (($error['status'] ?? null) === 'INVALID_ARGUMENT' && str_contains(strtolower((string) ($error['message'] ?? '')), 'registration token'));
    }

    private function accessToken(): string
    {
        if ($this->accessToken !== null) {
            return ($this->accessToken)();
        }

        if (blank($this->credentialsPath) || ! is_readable($this->credentialsPath)) {
            throw new PushNotConfigured('FCM_CREDENTIALS_PATH does not point to a readable service-account key.');
        }

        $cached = Cache::get('push:fcm-access-token');

        if (is_string($cached)) {
            return $cached;
        }

        try {
            $key = json_decode((string) file_get_contents($this->credentialsPath), true, flags: JSON_THROW_ON_ERROR);
            $fetched = (new ServiceAccountCredentials(self::SCOPE, $key))->fetchAuthToken();
        } catch (Throwable $exception) {
            throw new PushDeliveryFailed('Could not sign in to Google: '.$exception->getMessage(), previous: $exception);
        }

        $token = (string) ($fetched['access_token'] ?? '');

        if ($token === '') {
            throw new PushDeliveryFailed('Google gave no access token.');
        }

        Cache::put('push:fcm-access-token', $token, max(60, (int) ($fetched['expires_in'] ?? 3600) - 120));

        return $token;
    }
}
