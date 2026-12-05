<?php

namespace App\Services\AccountLinks;

use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Development delivery of the account code: writes it to the application log. It refuses to run in production,
 * because the log would then hold a live code and nothing would reach the person.
 */
class LogAccountCodeSender implements AccountCodeSender
{
    public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The log account-code sender must not be used in production: configure a real sender (ACCOUNT_LINK_SENDER).');
        }

        Log::info(sprintf('Account code %s for %s, expires %s.', $code, $contact->contact, $expiresAt->format('c')));
    }
}
