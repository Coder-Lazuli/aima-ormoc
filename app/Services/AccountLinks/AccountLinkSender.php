<?php

namespace App\Services\AccountLinks;

use App\Models\Contact;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Out-of-band delivery seam for account links (R1.17), the same idea as
 * App\Services\Otp\OtpSender: the code that issues a link never talks to a mail
 * or SMS provider directly, so delivery stays swappable and testable.
 */
interface AccountLinkSender
{
    /**
     * Deliver `$url` to the person reachable at `$contact`.
     */
    public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void;
}
