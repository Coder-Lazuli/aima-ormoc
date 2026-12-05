<?php

namespace App\Support;

use App\Enums\DeferralSeverity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Whether a donor may donate, and from when - the one definition every derivation in the
 * system shares (the desk gate, the donor page, the donation search, a drive's audience, a
 * request's match).
 *
 * Three things keep a donor out, and each is a date:
 *
 *  - **The interval**: the date of the last completed donation plus the standard interval
 *    (`Donor::DONATION_INTERVAL_DAYS`). A donor who has never donated has none.
 *  - **A deferral**: a `TEMPORARY` one lasts until its `deferred_until` date, which it always
 *    has; an `INDEFINITE` or `PERMANENT` one has none and never clears by itself (a lift
 *    removes it).
 *
 *  - **Age**: from the day they turn 66 (`DonorAge::MAXIMUM` is 65, included), and nothing lifts it (R4.1).
 *
 * The first two are R6.3's `GREATEST(last_donated_at + interval, deferred_until)`. Both are always
 * kept, because neither is the longer one by rule: a deferral can be as short as one day.
 *
 * **By date, never by time.** A donor is eligible *on* a day, from the start of it. The time
 * of day of the donation, of the deferral and of "now" plays no part (the owner's rule).
 *
 * "Is this donor free of an attempt in progress" is deliberately not here: it is about today
 * and not about a date, so a drive's projection must not ask it.
 *
 * Built by `Donor::standing()`. The SQL scopes on `Donor` state the same three terms in a
 * query; a parity test holds them to this class.
 */
final class DonorStanding
{
    /**
     * @throws \LogicException for a temporary deferral with no date, which the donors table
     *                         does not allow (it would be a donor the rules cannot place)
     */
    public function __construct(
        public readonly ?CarbonImmutable $lastDonatedOn,
        public readonly ?CarbonImmutable $intervalClearsOn,
        public readonly ?DeferralSeverity $deferral,
        public readonly ?CarbonImmutable $deferralClearsOn,
        public readonly ?CarbonImmutable $birthdate = null,
    ) {
        if ($deferral?->isTemporary() && $deferralClearsOn === null) {
            throw new \LogicException('A temporary deferral always has a date.');
        }
    }

    /**
     * Does a deferral on the donor row block on this day? The one reading of
     * `deferral_status` and `deferred_until`; `Donor::isDeferred()` asks it too.
     *
     * A `TEMPORARY` deferral always has a date (the donors table enforces it), so one without
     * is a fault and is refused loudly, not guessed at.
     *
     * @throws \LogicException
     */
    public static function deferralBlocksOn(?DeferralSeverity $deferral, ?CarbonInterface $until, CarbonInterface $day): bool
    {
        if ($deferral === null) {
            return false;
        }

        if (! $deferral->isTemporary()) {
            return true;
        }

        if ($until === null) {
            throw new \LogicException('A temporary deferral always has a date.');
        }

        return $until->toDateString() > $day->toDateString();
    }

    /** Is the donor past the oldest age to donate on this day (R4.1)? No date clears it. */
    public function isTooOldOn(CarbonInterface $day): bool
    {
        return $this->birthdate !== null && DonorAge::tooOldOn($this->birthdate, $day);
    }

    /** A deferral that no date clears: only a staff lift ends it. */
    public function isDeferredForGood(): bool
    {
        return $this->deferral !== null && ! $this->deferral->isTemporary();
    }

    /**
     * The first day this donor may donate, or null when nothing but a lift can free them
     * (a lasting deferral). A donor with no interval and no deferral is eligible from the
     * start of time, which is returned as null as well - ask `isEligibleOn()` to tell them apart.
     */
    public function earliestEligibleOn(): ?CarbonImmutable
    {
        if ($this->isDeferredForGood()) {
            return null;
        }

        $earliest = collect([$this->intervalClearsOn, $this->deferralClearsOn])
            ->filter()
            ->sortByDesc(fn (CarbonImmutable $date): int => $date->getTimestamp())
            ->first();

        // Too old by that day, or already today: no day makes them eligible, which is null here as for a lasting deferral.
        $day = $earliest !== null && $earliest->isFuture() ? $earliest : CarbonImmutable::today();

        return $this->isTooOldOn($day) ? null : $earliest;
    }

    public function isEligibleOn(CarbonInterface $day): bool
    {
        if ($this->isDeferredForGood() || $this->isTooOldOn($day)) {
            return false;
        }

        $date = $day->toDateString();

        foreach ([$this->intervalClearsOn, $this->deferralClearsOn] as $clears) {
            if ($clears !== null && $clears->toDateString() > $date) {
                return false;
            }
        }

        return true;
    }

    /** Which term is the one holding the donor out on this day, for the message. */
    public function blockedBy(CarbonInterface $day): ?string
    {
        if ($this->isEligibleOn($day)) {
            return null;
        }

        if ($this->isTooOldOn($day)) {
            return 'age';
        }

        if ($this->isDeferredForGood()) {
            return 'deferral';
        }

        $date = $day->toDateString();
        $deferral = $this->deferralClearsOn !== null && $this->deferralClearsOn->toDateString() > $date;
        $interval = $this->intervalClearsOn !== null && $this->intervalClearsOn->toDateString() > $date;

        // Both can hold; the later date is the one they are waiting for.
        if ($deferral && $interval) {
            return $this->deferralClearsOn->greaterThan($this->intervalClearsOn) ? 'deferral' : 'interval';
        }

        return $deferral ? 'deferral' : 'interval';
    }
}
