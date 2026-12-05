<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Push\PushDelivery;
use App\Support\RetryBackoff;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** R6.1: pushes one notice to one donor's phones, after the transaction that created it commits. */
class DeliverNotificationPush implements ShouldQueue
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

    public function handle(PushDelivery $push): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $push->deliver($user, $this->notificationId);
    }

    /** 10 then 60 seconds, each moved a little either way so retries after an outage do not land together (AGENTS.md 6.2). */
    public function backoff(): array
    {
        return RetryBackoff::jittered([10, 60]);
    }
}
