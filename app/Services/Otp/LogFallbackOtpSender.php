<?php

namespace App\Services\Otp;

use App\Models\Contact;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;

/**
 * Outside production, writes every code to its own log (storage/logs/otp.log) as well as delivering it: when an email
 * or text is slow or lost, a tester or a developer can read the code from the server instead of waiting. It is written
 * first, so it is there even when delivery fails, and on its own channel, so the log level does not hide it.
 *
 * Never in production, where a live code in a log would be a leak (the binding in AppServiceProvider decides).
 */
final class LogFallbackOtpSender implements OtpSender
{
    public function __construct(private readonly OtpSender $delivery) {}

    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        Log::channel('otp')->info("OTP {$code} for {$target->kind->value} {$target->contact} expires {$expiresAt->format('c')}");

        $this->delivery->send($target, $code, $expiresAt);
    }
}
