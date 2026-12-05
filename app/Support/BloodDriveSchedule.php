<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * R5.3: the rules a drive's schedule must satisfy when it is created or postponed. One place,
 * so the two actions and the form's hints cannot drift apart.
 *
 *  - `start` is not in the past, to the minute: a drive is announced ahead of time, never
 *    recorded after the fact (and a past start made its reminder name a date already behind
 *    us, Backlog B22).
 *  - `end` is after `start`, at least 1 hour and at most 24 hours later, so a drive may run
 *    overnight but cannot be a typo or a multi-day window.
 */
final class BloodDriveSchedule
{
    public const MIN_MINUTES = 60;

    public const MAX_MINUTES = 24 * 60;

    /**
     * @param  bool  $checkStart  whether `start` itself is being set, and so must not be past
     *
     * @throws ValidationException
     */
    public static function assertValid(CarbonInterface $start, CarbonInterface $end, bool $checkStart = true): void
    {
        $errors = self::errors($start, $end, $checkStart);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The same rules as {@see assertValid()}, as `['start' => message, 'end' => message]`, so a
     * form can show the action's own wording before anything is submitted.
     *
     * @return array<string, string>
     */
    public static function errors(CarbonInterface $start, CarbonInterface $end, bool $checkStart = true): array
    {
        $errors = [];

        if ($checkStart && $start->lt(now()->startOfMinute())) {
            $errors['start'] = 'A blood drive cannot start in the past.';
        }

        $minutes = ($end->getTimestamp() - $start->getTimestamp()) / 60;

        if ($minutes <= 0) {
            $errors['end'] = 'The end must be after the start.';
        } elseif ($minutes < self::MIN_MINUTES) {
            $errors['end'] = 'A blood drive must last at least 1 hour.';
        } elseif ($minutes > self::MAX_MINUTES) {
            $errors['end'] = 'A blood drive can last at most 24 hours.';
        }

        return $errors;
    }
}
