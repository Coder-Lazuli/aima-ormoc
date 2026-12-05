<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.4 (drafted): how long a temporary deferral runs, as staff state it: a number of days,
 * weeks, months or years from when it is made. It becomes the date `donors.deferred_until`
 * holds; eligibility reads that date and nothing else (DonorStanding).
 *
 * Any length from one day is allowed (the owner's rule), up to MAX_YEARS so a typing slip does
 * not defer someone for a century. Without a stated length a temporary deferral is the default
 * `DeferralSeverity::TEMPORARY_DAYS`, which the screening-failure deferral keeps using.
 */
final class DeferralPeriod
{
    public const MAX_YEARS = 10;

    /** @var array<string, string> */
    public const UNITS = [
        'days' => 'Days',
        'weeks' => 'Weeks',
        'months' => 'Months',
        'years' => 'Years',
    ];

    /**
     * The date the deferral ends, counted from the day it is made.
     *
     * @throws ValidationException when the amount is not a whole number of at least one, the
     *                             unit is unknown, or the period runs past MAX_YEARS
     */
    public static function until(CarbonInterface $from, mixed $amount, mixed $unit): CarbonImmutable
    {
        $number = filter_var($amount, FILTER_VALIDATE_INT);

        if ($number === false || $number < 1) {
            throw ValidationException::withMessages([
                'amount' => 'Give the length of the deferral as a whole number, at least 1.',
            ]);
        }

        if (! is_string($unit) || ! array_key_exists($unit, self::UNITS)) {
            throw ValidationException::withMessages([
                'unit' => 'Choose days, weeks, months or years.',
            ]);
        }

        $start = CarbonImmutable::parse($from)->startOfDay();

        $until = match ($unit) {
            'days' => $start->addDays($number),
            'weeks' => $start->addWeeks($number),
            'months' => $start->addMonthsNoOverflow($number),
            'years' => $start->addYearsNoOverflow($number),
        };

        if ($until->greaterThan($start->addYears(self::MAX_YEARS))) {
            throw ValidationException::withMessages([
                'amount' => 'A deferral can be at most '.self::MAX_YEARS.' years. For longer, defer the donor indefinitely.',
            ]);
        }

        return $until;
    }
}
