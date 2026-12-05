<?php

namespace Tests\Support;

use App\Services\Push\PushMessage;
use App\Services\Push\PushSender;
use Throwable;

/** A push sender that reaches nobody: it remembers what it was asked to send, and can be told to fail for a token. */
final class FakePushSender implements PushSender
{
    /** @var list<array{token: string, message: PushMessage}> */
    public array $sent = [];

    /** @var array<string, Throwable> */
    private array $failures = [];

    public function failFor(string $token, Throwable $error): self
    {
        $this->failures[$token] = $error;

        return $this;
    }

    public function send(string $token, PushMessage $message): void
    {
        if (isset($this->failures[$token])) {
            throw $this->failures[$token];
        }

        $this->sent[] = ['token' => $token, 'message' => $message];
    }

    /** @return list<string> */
    public function tokens(): array
    {
        return array_column($this->sent, 'token');
    }
}
