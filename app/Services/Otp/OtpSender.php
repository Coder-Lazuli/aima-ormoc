<?php

namespace App\Services\Otp;

use App\Models\Contact;
use DateTimeInterface;

/**
 * Out-of-band delivery seam for one-time codes. The R1.4 relay and the R1.3
 * ownership check must never talk to SMS/email providers directly; they send
 * through implementations of this interface, so delivery stays swappable in
 * tests and across providers.
 */
interface OtpSender
{
    /**
     * Deliver a one-time code to the person reachable at $target.
     *
     * $target is a Contact belonging to the recipient. The code is already
     * stored (hashed) on the contested contact; this method only delivers the
     * human-readable value.
     */
    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void;
}
