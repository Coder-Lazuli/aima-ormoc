<?php

namespace App\Services\Push;

/** How a push reaches one phone: the push service (FCM), or the log in development (config/push.php). */
interface PushSender
{
    /**
     * @throws PushTokenRejected the token is no longer a phone the service can reach: forget it
     * @throws PushDeliveryFailed the service could not be reached or refused for now: try again later
     * @throws PushNotConfigured the server has no way to send a push: skip it
     */
    public function send(string $token, PushMessage $message): void;
}
