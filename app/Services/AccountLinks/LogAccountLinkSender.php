<?php

namespace App\Services\AccountLinks;

use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Development delivery: writes the link to the application log so it can be
 * opened by hand until mail and SMS delivery exist.
 *
 * It refuses to run in production, because the log would then hold live
 * tokens that anyone able to read it could use to take over an account.
 */
class LogAccountLinkSender implements AccountLinkSender
{
    public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The log account-link sender must not be used in production: configure a real sender (ACCOUNT_LINK_SENDER).');
        }

        Log::info(sprintf(
            'Account link for %s %s, expires %s: %s',
            $contact->kind->value,
            $contact->contact,
            $expiresAt->format('c'),
            $url,
        ));
    }
}
