<?php

namespace App\Services\Facilities;

use App\Enums\AccountRole;
use App\Models\FacilityDecommission;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Str;

/**
 * R3.1: what the app admin who started a decommission is told when it finishes, and when it stops. Nobody else is: the
 * facility's own staff cannot sign in, and the other facilities learn from the effects (a withdrawn unit, a cancelled drive).
 */
class DecommissionNotices
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly FacilityInFlight $inFlight,
    ) {}

    public function finished(FacilityDecommission $run): void
    {
        $name = (string) $run->bsfVerified?->display_name;
        $done = $this->totalsSentence($run);

        $this->tell($run, 'FACILITY_DECOMMISSION_FINISHED', "Decommissioning of {$name} finished".($done === '' ? '.' : ": {$done}."));
    }

    public function stopped(FacilityDecommission $run): void
    {
        $facility = $run->bsfVerified;
        $name = (string) $facility?->display_name;
        $left = $facility === null ? '' : ' '.$this->inFlight->summary($facility);

        $this->tell($run, 'FACILITY_DECOMMISSION_STOPPED', sprintf(
            'Decommissioning of %s stopped%s: %s.%s Resume it from the Decommissioned list.',
            $name,
            $run->step === null ? '' : " at the {$run->step} step",
            rtrim((string) $run->last_error, '.'),
            $left,
        ));
    }

    private function tell(FacilityDecommission $run, string $code, string $message): void
    {
        $user = $run->startedBy?->user;

        if ($user === null) {
            return;
        }

        $this->notifications->create(
            code: $code,
            payload: ['facility_id' => $run->bsfVerified?->bsf_id, 'run_id' => $run->getKey(), 'message' => $message],
            recipients: [new NotificationRecipient($user, AccountRole::AppAdministrator)],
        );
    }

    /** What the steps settled, as "3 attempts cancelled, 12 units transferred out". */
    private function totalsSentence(FacilityDecommission $run): string
    {
        $parts = [];

        foreach ($run->totals ?? [] as $step => $counts) {
            if ($step === 'in_flight_when_started' || ! is_array($counts)) {
                continue;
            }

            foreach ($counts as $what => $count) {
                if ((int) $count > 0) {
                    $parts[] = $count.' '.Str::of($what)->replace('_', ' ');
                }
            }
        }

        return implode(', ', $parts);
    }
}
