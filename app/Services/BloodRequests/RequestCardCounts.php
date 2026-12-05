<?php

namespace App\Services\BloodRequests;

/**
 * The three inputs R7.4's aggregate card is computed from.
 *
 * A value object rather than three loose integers because the card's arithmetic
 * is the requirement's own (GREATEST(0, open_slots - ongoing_donations)) and is
 * read in more than one place - the single-request card and the donor feed
 * entry. Naming them here keeps the order of the subtraction from being
 * something a caller has to remember.
 *
 * Deliberately carries no slot, no component, and no donor: the card is
 * aggregated across every component precisely because R7.4 forbids the public
 * tier a per-component breakdown, so there is nothing here that could.
 */
final class RequestCardCounts
{
    public function __construct(
        public readonly int $openSlots,
        public readonly int $ongoingDonations,
        public readonly int $readyUnits,
    ) {}
}
