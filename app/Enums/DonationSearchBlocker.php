<?php

namespace App\Enums;

/**
 * R4.1, B75: why a person found in the donation-attempt search cannot be picked.
 * Staff are shown one word, never why: a donor who is donating, deferred or inside the
 * donation interval all read the same, so another bank's attempt or deferral is not disclosed.
 * What this blood bank may know is on the donor's own page.
 */
enum DonationSearchBlocker: string
{
    case NotAvailable = 'NOT_AVAILABLE';

    public function label(): string
    {
        return 'Not available';
    }

    /** What staff are told when they try to pick the person anyway. */
    public function message(): string
    {
        return 'This person is not available to donate today.';
    }
}
