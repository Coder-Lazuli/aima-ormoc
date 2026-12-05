<?php

namespace App\Services\AccountLinks;

use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Outside production, writes every password-reset code to the OTP log (storage/logs/otp.log) as well as delivering
 * it, for the reason given on LogFallbackAccountLinkSender. Written first, on its own channel, and never in
 * production.
 */
final class LogFallbackAccountCodeSender implements AccountCodeSender
{
    public function __construct(private readonly AccountCodeSender $delivery) {}

    public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
    {
        Log::channel('otp')->info(sprintf('Account code %s for %s, expires %s.', $code, $contact->contact, $expiresAt->format('c')));

        $this->delivery->send($user, $contact, $code, $expiresAt);
    }
}
