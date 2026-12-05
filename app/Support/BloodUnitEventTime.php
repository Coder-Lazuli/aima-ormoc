<?php

namespace App\Support;

use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * R4.2 (drafted): when a step of a blood unit's life happened.
 *
 * Staff are often too busy to record in real time, so a step may be recorded at the time staff
 * state, and it is theirs to attest. Two things are refused: a time in the future, and a time
 * before the unit's previous event (a unit cannot move backwards). Without a stated time a step
 * happens when it is recorded. The same rule as DonationEventTime, for a unit's own timeline.
 */
final class BloodUnitEventTime
{
    /**
     * @throws ValidationException when the stated time is in the future or before the previous event
     */
    public static function resolve(BloodUnit $unit, ?CarbonInterface $stated, Carbon $recordedAt): Carbon
    {
        if ($stated === null) {
            return $recordedAt;
        }

        $at = Carbon::parse($stated);

        if ($at->gt($recordedAt)) {
            throw ValidationException::withMessages([
                'occurred_at' => 'That time is in the future.',
            ]);
        }

        $previous = self::previous($unit);

        // Compared to the minute: a time is stated to the minute, an event is stored to the second.
        if ($previous !== null && $at->lt($previous->occured_at->copy()->startOfMinute())) {
            throw ValidationException::withMessages([
                'occurred_at' => 'This cannot be before the previous step, '.$previous->action->getLabel().', at '.$previous->occured_at->format('M j, Y g:i A').'.',
            ]);
        }

        return $at;
    }

    /** The unit's latest event that still stands. */
    public static function previous(BloodUnit $unit): ?BloodUnitTimeline
    {
        return $unit->timeline()
            ->whereNull('voided_at')
            ->orderByDesc('occured_at')
            ->orderByDesc('id')
            ->first();
    }
}
