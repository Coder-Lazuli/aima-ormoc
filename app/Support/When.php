<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * How a moment reads on screen: "Today at 2:30 PM" and "Tomorrow at 9:00 AM", and any other day by its date and time.
 * Times are 12-hour with AM/PM.
 */
final class When
{
    public const EXACT = 'M j, Y g:i A';

    public const DATE = 'M j, Y';

    /** A moment: Today or Tomorrow with the time, otherwise the date and time. */
    public static function moment(mixed $moment, ?string $timezone = null, ?CarbonInterface $now = null): ?string
    {
        if (blank($moment)) {
            return null;
        }

        [$at, $now] = self::both($moment, $timezone, $now);

        return match (self::days($at, $now)) {
            0 => 'Today at '.$at->format('g:i A'),
            1 => 'Tomorrow at '.$at->format('g:i A'),
            default => $at->format(self::EXACT),
        };
    }

    /** A date with no time of day: Today, Tomorrow, otherwise the date. */
    public static function day(mixed $date, ?string $timezone = null, ?CarbonInterface $now = null): ?string
    {
        if (blank($date)) {
            return null;
        }

        [$at, $now] = self::both($date, $timezone, $now);

        return match (self::days($at, $now)) {
            0 => 'Today',
            1 => 'Tomorrow',
            default => $at->format(self::DATE),
        };
    }

    /**
     * How long ago a moment was, for a list that is read for what is waiting: "Just now", "12m ago", "3h ago",
     * "2d ago": the larger unit alone once there is one. From a week on, the age is not what is read, so it is the
     * moment itself (moment()). One that lies ahead of the clock, from a few seconds of drift between machines, reads
     * as just now.
     */
    public static function ago(mixed $moment, ?string $timezone = null, ?CarbonInterface $now = null): ?string
    {
        if (blank($moment)) {
            return null;
        }

        [$at, $now] = self::both($moment, $timezone, $now);

        $minutes = max(0, (int) floor($at->diffInSeconds($now, false) / 60));
        $hours = intdiv($minutes, 60);
        $days = intdiv($hours, 24);

        return match (true) {
            $at->greaterThan($now) || $minutes < 1 => 'Just now',
            $minutes < 60 => $minutes.'m ago',
            $hours < 24 => $hours.'h ago',
            $days < 7 => $days.'d ago',
            default => self::moment($at, $timezone, $now),
        };
    }

    /** The whole timestamp, shown on hover so the exact moment is always findable. */
    public static function full(mixed $moment, ?string $timezone = null): ?string
    {
        return blank($moment) ? null : self::both($moment, $timezone, null)[0]->format('l, '.self::EXACT);
    }

    /** Calendar days from now to the moment: 0 is today, 1 tomorrow. */
    private static function days(Carbon $at, Carbon $now): int
    {
        return (int) $now->copy()->startOfDay()->diffInDays($at->copy()->startOfDay(), false);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private static function both(mixed $moment, ?string $timezone, ?CarbonInterface $now): array
    {
        $timezone ??= config('app.timezone');

        return [
            Carbon::parse($moment)->setTimezone($timezone),
            ($now === null ? Carbon::now() : Carbon::instance($now))->setTimezone($timezone),
        ];
    }
}
