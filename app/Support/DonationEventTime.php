<?php

namespace App\Support;

use App\Enums\DonationAction;
use App\Models\BloodDrive;
use App\Models\DonationAttempt;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * R4.1 (drafted): when a step of a donation attempt happened.
 *
 * Staff are often too busy to record in real time, so a step may be recorded at the time staff
 * state, and it is theirs to attest. Two things are refused: a time in the future, and a time
 * before the previous event on the same attempt (an attempt cannot move backwards). Being
 * outside the linked drive's hours is never refused; it is kept on the entry, as for the start.
 *
 * Without a stated time a step happens when it is recorded. One place states this, so the stage
 * results, the cancellations and the collection cannot drift apart.
 */
final class DonationEventTime
{
    /**
     * @throws ValidationException when the stated time is in the future or before the previous event
     */
    public static function resolve(DonationAttempt $attempt, ?CarbonInterface $stated, Carbon $recordedAt): Carbon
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

        // A note in the log (a correction) is not a step, so it is not the step this one cannot come before.
        $previous = $attempt->timeline()->whereNotIn('action', DonationAction::logOnlyValues())->orderByDesc('occured_at')->orderByDesc('id')->first();
        $floor = $previous?->occured_at ?? $attempt->started_at;

        // Compared to the minute: a time is stated to the minute, an event is stored to the second.
        if ($floor !== null && $at->lt($floor->copy()->startOfMinute())) {
            throw ValidationException::withMessages([
                'occurred_at' => $previous !== null && $previous->action !== DonationAction::Applied
                    ? 'This cannot be before the previous step, '.$previous->action->getLabel().', at '.$floor->format('M j, Y g:i A').'.'
                    : 'This cannot be before the attempt began, at '.$floor->format('M j, Y g:i A').'.',
            ]);
        }

        return $at;
    }

    /**
     * What is kept on the entry when the time is not simply now: that it was recorded after the
     * fact, and that it falls outside the linked drive's hours.
     *
     * @return array<string, bool>
     */
    public static function details(DonationAttempt $attempt, Carbon $at, Carbon $recordedAt): array
    {
        $details = [];

        if ($at->lt($recordedAt->copy()->subMinute())) {
            $details['recorded_after_the_fact'] = true;
        }

        if ($attempt->from_blood_drive_id !== null) {
            $drive = BloodDrive::query()->find($attempt->from_blood_drive_id);

            if ($drive !== null && ! $drive->containsTime($at)) {
                $details['outside_drive_window'] = true;
            }
        }

        return $details;
    }
}
