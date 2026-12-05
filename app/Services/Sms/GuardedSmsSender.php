<?php

namespace App\Services\Sms;

use App\Support\Outbound\OutboundGuard;
use Illuminate\Support\Facades\Log;

/**
 * Puts the outbound guard in front of the sender that reaches real phones. With the guard on (config/outbound.php), a
 * text goes only to the team's own numbers (UAT_PHONES); any other number is skipped and written to
 * storage/logs/outbound.log, without an error, so a seeded account's notice does not text a stranger. Off, or in
 * production, every text goes through.
 */
final class GuardedSmsSender implements SmsSender
{
    public function __construct(private readonly SmsSender $delivery) {}

    public function send(string $to, string $message): void
    {
        if (OutboundGuard::active() && ! OutboundGuard::mayText($to)) {
            Log::channel('outbound')->info("SMS to {$to} skipped, not one of the team's numbers (UAT_PHONES).");

            return;
        }

        $this->delivery->send($to, $message);
    }
}
