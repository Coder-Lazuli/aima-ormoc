<?php

namespace App\Services\Push;

use App\Models\UserWebPushSubscription;

/** How a push reaches one browser (B176): through the browser's own push service, signed with this server's VAPID keys. */
interface WebPushSender
{
    /**
     * @throws PushTokenRejected the push service no longer knows the subscription (404 or 410): forget it
     * @throws PushDeliveryFailed the service could not be reached or refused for now: try again later
     * @throws PushNotConfigured the server has no VAPID keys: skip it
     */
    public function send(UserWebPushSubscription $subscription, PushMessage $message): void;
}
