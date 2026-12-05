<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * R7.8, R7.9: the date range of a report, written once for the facility's reports and the app administrator's: a first
 * and a last day, at most a year, read as the whole of those days.
 */
final class ReportRange
{
    /** The longest range a report takes, in days. */
    public const MAX_DAYS = 366;

    /** Why the range cannot be read, or null when it can. */
    public static function error(?string $from, ?string $to): ?string
    {
        $start = self::date($from);
        $end = self::date($to);

        return match (true) {
            $start === null || $end === null => 'Choose the first and last day.',
            $end->lessThan($start) => 'The last day is before the first.',
            $start->diffInDays($end) >= self::MAX_DAYS => 'A report covers at most a year.',
            default => null,
        };
    }

    public static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    public static function label(?string $from, ?string $to): string
    {
        $start = self::date($from);
        $end = self::date($to);

        return $start === null || $end === null ? '' : $start->format('M j, Y').' to '.$end->format('M j, Y');
    }

    /**
     * The range as the whole of its days, first moment to last.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    public static function bounds(CarbonInterface $from, CarbonInterface $to): array
    {
        return [$from->copy()->startOfDay(), $to->copy()->endOfDay()];
    }
}
