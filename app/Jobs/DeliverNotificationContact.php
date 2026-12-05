<?php

namespace App\Jobs;

use App\Models\NotificationAudience;
use App\Services\Notifications\NoticeDelivery;
use App\Services\Notifications\NotificationService;
use App\Support\RetryBackoff;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverNotificationContact implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public readonly int $notificationId,
        public readonly int $userId,
    ) {
        $this->afterCommit = true;
    }

    public function handle(NotificationService $notifications, NoticeDelivery $delivery): void
    {
        $audience = NotificationAudience::query()
            ->with(['user', 'notification'])
            ->where('notification_id', $this->notificationId)
            ->where('user_id', $this->userId)
            ->first();

        if ($audience === null || $audience->user === null) {
            return;
        }

        $notification = $audience->notification;
        $type = $notification?->type()->first();

        if ($notification === null || $type === null || ! $type->active) {
            return;
        }

        if (! $notifications->canAttemptContactDelivery($type, $audience->user, $audience->role)) {
            return;
        }

        foreach ($notifications->deliverableContacts($type, $audience->user) as $contact) {
            $delivery->send($contact, $type, $notification);
        }
    }

    /** 10 then 60 seconds, each moved a little either way so retries after a mail failure do not land together (AGENTS.md 6.2). */
    public function backoff(): array
    {
        return RetryBackoff::jittered([10, 60]);
    }
}
