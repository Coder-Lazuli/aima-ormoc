<?php

namespace App\Services\Push;

use App\Models\UserWebPushSubscription;
use GuzzleHttp\Client;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * Sends a push to a browser with `minishlink/web-push` (R6.1, B176): the payload is encrypted for that browser
 * (RFC 8291) and the request signed with this server's VAPID keys. It expires after a day and has a topic per notice, so
 * a retry replaces the push instead of showing twice, and a browser that was shut for a week is not told of an old reminder.
 *
 * The request goes only to the address the browser gave, which the subscription step has already limited to the push
 * services' own hosts; redirects are not followed, so a push service cannot send the server elsewhere.
 */
final class MinishlinkWebPushSender implements WebPushSender
{
    public function __construct(
        private readonly ?string $publicKey,
        private readonly ?string $privateKey,
        private readonly string $subject,
        private readonly ?ClientInterface $client = null,
    ) {}

    public function send(UserWebPushSubscription $subscription, PushMessage $message): void
    {
        if (blank($this->publicKey) || blank($this->privateKey)) {
            throw new PushNotConfigured('WEBPUSH_VAPID_PUBLIC_KEY and WEBPUSH_VAPID_PRIVATE_KEY are not set.');
        }

        try {
            $webPush = new WebPush(
                ['VAPID' => ['subject' => $this->subject, 'publicKey' => $this->publicKey, 'privateKey' => $this->privateKey]],
                ['TTL' => 86400, 'urgency' => 'normal', 'topic' => 'notice-'.$message->notificationId],
                $this->client ?? new Client(['timeout' => 10, 'allow_redirects' => false, 'http_errors' => false]),
            );
            $report = $webPush->sendOneNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'publicKey' => $subscription->p256dh,
                    'authToken' => $subscription->auth,
                    'contentEncoding' => 'aes128gcm',
                ]),
                $message->webPayload(),
            );
        } catch (Throwable $exception) {
            throw new PushDeliveryFailed('The push could not be sent: '.$exception->getMessage(), previous: $exception);
        }

        $status = $report->getResponse()?->getStatusCode();

        // The library counts anything under 400 as sent, a redirect (which is not followed) included: only a 2xx is a push taken.
        if ($report->isSuccess() && $status !== null && $status >= 200 && $status < 300) {
            return;
        }

        if ($report->isSubscriptionExpired()) {
            throw new PushTokenRejected("The push service no longer knows this browser (it answered {$status}: {$report->getReason()}).");
        }

        throw new PushDeliveryFailed('The push service answered '.($status ?? 'nothing').': '.$report->getReason());
    }
}
