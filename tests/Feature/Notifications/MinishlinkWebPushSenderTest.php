<?php

use App\Models\UserWebPushSubscription;
use App\Services\Push\MinishlinkWebPushSender;
use App\Services\Push\PushDeliveryFailed;
use App\Services\Push\PushMessage;
use App\Services\Push\PushNotConfigured;
use App\Services\Push\PushTokenRejected;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;

/*
| R6.1 (B176): the one place that talks to a browser's push service. What matters is what it sends (the generic line and
| the notice id, encrypted for that browser, to that browser's address and no other) and how it reads the answer: a
| subscription the service no longer knows is dropped, anything else is tried again.
*/

/** @return array{0: MinishlinkWebPushSender, 1: ArrayObject<int, array{request: RequestInterface}>} */
function webPushSenderAnswering(Response ...$answers): array
{
    $history = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($history));
    $keys = VAPID::createVapidKeys();

    return [new MinishlinkWebPushSender($keys['publicKey'], $keys['privateKey'], 'https://aima.example.org', new Client(['handler' => $stack, 'http_errors' => false])), $history];
}

function browserSubscriptionRow(): UserWebPushSubscription
{
    // A real P-256 public key and a 16-byte secret, as a browser would give: the payload is encrypted for them.
    $browserKey = VAPID::createVapidKeys()['publicKey'];

    return new UserWebPushSubscription([
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
        'p256dh' => $browserKey,
        'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
    ]);
}

it('posts the encrypted generic push to the browser\'s own address, with a day to live and a topic for the notice (R6.1)', function (): void {
    [$sender, $history] = webPushSenderAnswering(new Response(201));

    $sender->send(browserSubscriptionRow(), new PushMessage(42, webUrl: '/donor/notifications'));

    $request = $history[0]['request'];
    $body = (string) $request->getBody();

    expect($history)->toHaveCount(1)
        ->and((string) $request->getUri())->toBe('https://fcm.googleapis.com/fcm/send/abc123')
        ->and($request->getHeaderLine('TTL'))->toBe('86400')
        ->and($request->getHeaderLine('Topic'))->toBe('notice-42')
        ->and($request->getHeaderLine('Authorization'))->toContain('vapid')
        ->and($body)->not->toContain('notification')->not->toContain('AIMA')->not->toBe('');
});

it('drops a subscription the push service no longer knows (R6.1)', function (int $status): void {
    [$sender] = webPushSenderAnswering(new Response($status));

    expect(fn () => $sender->send(browserSubscriptionRow(), new PushMessage(1)))->toThrow(PushTokenRejected::class);
})->with([404, 410]);

it('treats any other refusal, an outage or a redirect as a failure to try again, keeping the subscription (R6.1)', function (int $status): void {
    [$sender] = webPushSenderAnswering(new Response($status));

    expect(fn () => $sender->send(browserSubscriptionRow(), new PushMessage(1)))->toThrow(PushDeliveryFailed::class);
})->with([
    'too many requests' => 429,
    'unavailable' => 503,
    'server key refused' => 401,
    'a redirect, not followed' => 302,
]);

it('is skipped, not failed, with no browser push keys set up (R6.1)', function (?string $public, ?string $private): void {
    $sender = new MinishlinkWebPushSender($public, $private, 'https://aima.example.org');

    expect(fn () => $sender->send(browserSubscriptionRow(), new PushMessage(1)))->toThrow(PushNotConfigured::class);
})->with([[null, null], ['only-a-public-key', null], [null, 'only-a-private-key']]);
