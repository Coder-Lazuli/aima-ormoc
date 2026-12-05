<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * R1.16, R4.1 - the ages a person may be: at least 16 to be registered (anyone, whatever access), and 16 to 65 to donate,
 * both ends included. Written once, as dates, so the forms, the actions and the eligibility queries cannot disagree.
 *
 * Age is by date, never by time of day: a person turns 16 at the start of their 16th birthday, and 65 holds until the day
 * before their 66th. A birthday that does not exist in the year (29 February) is read as the last day of February.
 */
final class DonorAge
{
    /** The youngest a person is registered or donates (16 itself is accepted). */
    public const MINIMUM = 16;

    /** The oldest a person donates (65 itself is accepted; from the 66th birthday they are not eligible). */
    public const MAXIMUM = 65;

    /** Under this age a parent's consent is recorded on the donation attempt. */
    public const ADULT = 18;

    /** The latest birthdate of someone who is old enough on $day, to the end of that day (a picker can carry a time). */
    public static function latestBirthdate(?CarbonInterface $day = null): CarbonImmutable
    {
        return CarbonImmutable::parse($day ?? now())->subYearsNoOverflow(self::MINIMUM)->endOfDay();
    }

    /** The earliest birthdate of someone not yet past the oldest age on $day, from the start of that day. */
    public static function earliestBirthdate(?CarbonInterface $day = null): CarbonImmutable
    {
        return CarbonImmutable::parse($day ?? now())->subYearsNoOverflow(self::MAXIMUM + 1)->addDay()->startOfDay();
    }

    /** Is a person born on $birthdate past the oldest age to donate on $day? One reading, for PHP and for the queries. */
    public static function tooOldOn(CarbonInterface|string $birthdate, CarbonInterface $day): bool
    {
        return CarbonImmutable::parse($birthdate)->toDateString() <= self::pastOldestBirthdate($day);
    }

    /** The birthdate on or before which a person is past the oldest age on $day, as a date. */
    public static function pastOldestBirthdate(CarbonInterface $day): string
    {
        return CarbonImmutable::parse($day)->subYearsNoOverflow(self::MAXIMUM + 1)->toDateString();
    }

    public static function tooYoungOn(CarbonInterface|string $birthdate, CarbonInterface $day): bool
    {
        return CarbonImmutable::parse($birthdate)->toDateString() > self::latestBirthdate($day)->toDateString();
    }

    /** Whole years old on $day. */
    public static function ageOn(CarbonInterface|string $birthdate, CarbonInterface $day): int
    {
        $interval = CarbonImmutable::parse($birthdate)->startOfDay()->diff(CarbonImmutable::parse($day)->startOfDay());

        return $interval->invert === 1 ? 0 : $interval->y;
    }

    /** Whether a parent's consent is recorded for a donation by this person on $day (16 and 17). */
    public static function needsParentalConsent(CarbonInterface|string $birthdate, CarbonInterface $day): bool
    {
        return self::ageOn($birthdate, $day) < self::ADULT;
    }
}
