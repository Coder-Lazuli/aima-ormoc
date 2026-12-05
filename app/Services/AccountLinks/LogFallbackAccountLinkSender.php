<?php

namespace App\Services\AccountLinks;

use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Outside production, writes every activation and reset link to the OTP log (storage/logs/otp.log) as well as
 * delivering it, so a slow or lost email does not stop a tester. Written first, so it is there even when delivery
 * fails, and on its own channel, so the log level does not hide it.
 *
 * Never in production: the link lets whoever opens it set the account's password, so a live one in a log would let
 * anyone who can read the log take the account (the binding in AppServiceProvider decides).
 */
final class LogFallbackAccountLinkSender implements AccountLinkSender
{
    public function __construct(private readonly AccountLinkSender $delivery) {}

    public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
    {
        Log::channel('otp')->info(sprintf(
            'Account link for %s %s, expires %s: %s',
            $contact->kind->value,
            $contact->contact,
            $expiresAt->format('c'),
            $url,
        ));

        $this->delivery->send($user, $contact, $url, $expiresAt);
    }
}
