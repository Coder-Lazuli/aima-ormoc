<?php

namespace App\Services\AccountLinks;

use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Out-of-band delivery of the 6-digit code a mobile number gets in place of an account link (R1.9, R1.17), the same
 * idea as AccountLinkSender: the code that issues it never talks to an SMS provider directly.
 */
interface AccountCodeSender
{
    /**
     * Deliver `$code` to the mobile number `$contact`.
     */
    public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void;
}
