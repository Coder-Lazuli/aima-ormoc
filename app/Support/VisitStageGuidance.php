<?php

namespace App\Support;

/**
 * What a donor is told while a visit is in progress (R4.3): the step they are waiting for and what to expect from it.
 * One place, so the donor panel's Home and the donor API say the same thing.
 */
final class VisitStageGuidance
{
    /**
     * @param  string  $statusValue  A `DonationAttemptStatus` value.
     * @return array{stage: string, instruction: string} `stage` is empty when no step is named.
     */
    public static function for(string $statusValue): array
    {
        [$stage, $instruction] = match ($statusValue) {
            'WAITING_INTERVIEW' => ['interview', 'Staff will ask about your health and donation history. Stay nearby for your call.'],
            'WAITING_EXAMINATION' => ['physical examination', 'Staff will examine you before the next screening step. Stay nearby for your call.'],
            'WAITING_CHECKUP' => ['checkup', 'Staff will review your health before initial screening.'],
            'WAITING_INITIAL_SCREENING' => ['initial screening', 'Staff will check your blood type and haemoglobin before collection.'],
            'WAITING_PHLEBOTOMY' => ['blood collection', 'Staff will guide you through collection. Tell staff if you feel uncomfortable.'],
            default => ['', 'Staff decide if you can donate after screening.'],
        };

        return ['stage' => $stage, 'instruction' => $instruction];
    }
}
