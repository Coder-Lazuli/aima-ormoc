<?php

namespace App\Services\Push;

use RuntimeException;

/** The server has no way to send a push (no Firebase credentials, or the log sender in production). Not a failure: skipped. */
final class PushNotConfigured extends RuntimeException
{
    public static function inProduction(string $sender): self
    {
        return new self("The [{$sender}] push sender is for development and cannot run in production.");
    }
}
