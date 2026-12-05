<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Development delivery: writes the text message to the application log. It refuses to run in production, because
 * the log would then hold live codes and links and nothing would reach the person.
 */
class LogSmsSender implements SmsSender
{
    public function send(string $to, string $message): void
    {
        if (app()->isProduction()) {
            throw SmsNotConfigured::inProduction('log');
        }

        Log::info("SMS to {$to}: {$message}");
    }
}
