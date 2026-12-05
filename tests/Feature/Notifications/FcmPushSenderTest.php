<?php

use App\Services\Push\FcmPushSender;
use App\Services\Push\PushDeliveryFailed;
use App\Services\Push\PushMessage;
use App\Services\Push\PushNotConfigured;
use App\Services\Push\PushTokenRejected;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| R6.1: the one place that talks to Firebase. What matters is what it sends (nothing but the generic line and the notice
| id) and how it reads Firebase's answer: a token Firebase no longer knows is dropped, anything else is tried again.
*/

function fcmSender(): FcmPushSender
{
    return new FcmPushSender('aima-ormoc', null, fn (): string => 'an-access-token');
}

it('sends Firebase only the generic line, the notice id and a tag that makes a repeat replace itself (R6.1)', function (): void {
    Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/aima-ormoc/messages/1'])]);

    fcmSender()->send('phone-token', new PushMessage(42));

    Http::assertSent(function (Request $request): bool {
        $message = $request->data()['message'];

        return $request->url() === 'https://fcm.googleapis.com/v1/projects/aima-ormoc/messages:send'
            && $request->hasHeader('Authorization', 'Bearer an-access-token')
            && $message['token'] === 'phone-token'
            && $message['notification'] === ['title' => PushMessage::TITLE, 'body' => PushMessage::BODY]
            && $message['data'] === ['notification_id' => '42']
            && $message['android']['notification']['tag'] === 'notice-42';
    });
});

it('treats an answer saying the phone is gone as a token to forget (R6.1)', function (array $body, int $status): void {
    Http::fake(['fcm.googleapis.com/*' => Http::response($body, $status)]);

    expect(fn () => fcmSender()->send('phone-token', new PushMessage(1)))->toThrow(PushTokenRejected::class);
})->with([
    'unregistered' => [['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404],
    'not a registration token' => [['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token']], 400],
]);

it('treats any other refusal or an outage as a failure to try again, keeping the token (R6.1)', function (int $status, string $reason): void {
    Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => $reason]], $status)]);

    expect(fn () => fcmSender()->send('phone-token', new PushMessage(1)))->toThrow(PushDeliveryFailed::class);
})->with([
    'unavailable' => [503, 'UNAVAILABLE'],
    'too many requests' => [429, 'QUOTA_EXCEEDED'],
    'server credentials refused' => [401, 'UNAUTHENTICATED'],
    'a bad request of ours' => [400, 'INVALID_ARGUMENT'],
]);

it('is skipped, not failed, with no Firebase project or key set up (R6.1)', function (): void {
    Http::fake();

    expect(fn () => (new FcmPushSender(null, null))->send('phone-token', new PushMessage(1)))->toThrow(PushNotConfigured::class)
        ->and(fn () => (new FcmPushSender('aima-ormoc', null))->send('phone-token', new PushMessage(1)))->toThrow(PushNotConfigured::class);

    Http::assertNothingSent();
});
