<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Log;

/** Development delivery: writes the push to the application log. It refuses to run in production, where nothing would reach the phone. */
final class LogPushSender implements PushSender
{
    public function send(string $token, PushMessage $message): void
    {
        if (app()->isProduction()) {
            throw PushNotConfigured::inProduction('log');
        }

        Log::info('Push for notice '.$message->notificationId.' to a phone ('.substr($token, 0, 8).'...).');
    }
}
