<?php

namespace App\Services\Push;

use App\Models\NotificationAudience;
use App\Models\User;
use App\Support\Outbound\OutboundGuard;
use Illuminate\Support\Facades\Log;

/**
 * R6.1: pushes one notice to the phones and browsers a person is signed in on. Only a notice that the list of one of their panels
 * shows and they have not read yet is pushed (a donor's `forDonorInbox`, a staff panel's own role's), so the list's rules are the
 * push's: a group switched off or a notice sent during a break is not in a donor's list, so it is not pushed; a notice for another
 * panel's role, a deleted one, or one for an account that can no longer enter the panel is not either.
 *
 * A browser is subscribed per panel (B178), and its push says which panel's Notifications page to open. A phone is the donor app's.
 */
class PushDelivery
{
    public function __construct(
        private readonly PushSender $phones,
        private readonly WebPushSender $browsers,
    ) {}

    /**
     * @throws PushDeliveryFailed when the push service failed for a phone or browser, after trying the person's others
     */
    public function deliver(User $user, int $notificationId): void
    {
        $phones = $user->pushTokens()->get();
        $browsers = $user->webPushSubscriptions()->get();

        if ($phones->isEmpty() && $browsers->isEmpty()) {
            return;
        }

        // A notice is addressed to one role, so to one panel; one for every role is on every panel's list.
        $receipt = NotificationAudience::query()->forUser($user)->where('notification_id', $notificationId)->first();

        if ($receipt === null) {
            return;
        }

        $addressed = PushPanel::forRole($receipt->role);
        $panels = collect($addressed === null ? PushPanel::cases() : [$addressed])
            ->filter(fn (PushPanel $panel): bool => $panel->admits($user)
                && $panel->inbox($user)->unread()->where('notification_audience.notification_id', $notificationId)->exists())
            ->values();

        if ($panels->isEmpty()) {
            return;
        }

        if (OutboundGuard::active() && ! OutboundGuard::mayPush($user)) {
            Log::channel('outbound')->info("Push for notice {$notificationId} skipped, the person holds none of the team's contacts (UAT_EMAILS, UAT_PHONES).");

            return;
        }

        $failure = null;

        // The Android app is the donor's.
        $message = new PushMessage($notificationId);
        foreach ($panels->contains(PushPanel::Donor) ? $phones : [] as $token) {
            try {
                $this->phones->send($token->token, $message);
            } catch (PushTokenRejected) {
                $token->delete();
            } catch (PushDeliveryFailed $exception) {
                $failure ??= $exception;
            } catch (PushNotConfigured) {
                break;
            }
        }

        // A browser is told which page to open: a path on this site, which its service worker opens. A browser on several of the
        // panels this notice is on is pushed once.
        $sent = [];
        foreach ($browsers->filter(fn ($subscription): bool => $panels->contains($subscription->panel)) as $subscription) {
            $path = $subscription->panel->notificationsPath($user);

            if ($path === null || isset($sent[$subscription->endpoint_hash])) {
                continue;
            }

            $sent[$subscription->endpoint_hash] = true;

            try {
                $this->browsers->send($subscription, new PushMessage($notificationId, webUrl: $path));
            } catch (PushTokenRejected $exception) {
                // Said in the log, never silently: a browser dropped for the wrong reason is otherwise a push that just never comes.
                Log::info("Browser push subscription {$subscription->id} removed for notice {$notificationId}: {$exception->getMessage()}");
                $subscription->delete();
            } catch (PushDeliveryFailed $exception) {
                $failure ??= $exception;
            } catch (PushNotConfigured) {
                break;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
