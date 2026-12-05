<?php

namespace Tests\Support;

use App\Models\UserWebPushSubscription;
use App\Services\Push\PushMessage;
use App\Services\Push\WebPushSender;
use Throwable;

/** A browser push sender that reaches nobody: it remembers what it was asked to send, and can be told to fail for an endpoint. */
final class FakeWebPushSender implements WebPushSender
{
    /** @var list<array{endpoint: string, message: PushMessage}> */
    public array $sent = [];

    /** @var array<string, Throwable> */
    private array $failures = [];

    public function failFor(string $endpoint, Throwable $error): self
    {
        $this->failures[$endpoint] = $error;

        return $this;
    }

    public function send(UserWebPushSubscription $subscription, PushMessage $message): void
    {
        if (isset($this->failures[$subscription->endpoint])) {
            throw $this->failures[$subscription->endpoint];
        }

        $this->sent[] = ['endpoint' => $subscription->endpoint, 'message' => $message];
    }

    /** @return list<string> */
    public function endpoints(): array
    {
        return array_column($this->sent, 'endpoint');
    }
}
