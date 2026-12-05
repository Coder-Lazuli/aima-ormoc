<?php

namespace App\Services\Facilities;

use App\Enums\FacilityDecommissionStatus;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use Illuminate\Support\Str;

/**
 * R3.1: what a decommissioned facility's page tells an app admin about its decommission. It explains where the run
 * stands in plain words, and lists each step with whether it is done, under way, waiting or stopped.
 */
class DecommissionProgress
{
    /** What each step does, as the page says it while that step is under way. */
    private const DOING = [
        'attempts' => 'cancelling its open donation attempts and releasing the paper requests they created',
        'targets' => 'changing the donations in progress at other banks that were for it to those banks\' own inventory',
        'requests' => 'cancelling its open blood requests and releasing the units linked to them',
        'units' => 'settling its units: processing ones are discarded; quarantined, stored and on-the-way ones are transferred out of the system; units on their way to it go back to the sender',
        'drives' => 'cancelling its upcoming blood drives and removing it as a partner of other facilities\' drives',
    ];

    /** The short name of each step, in the steps table. */
    private const LABELS = [
        'attempts' => 'Open donation attempts',
        'targets' => 'Donations at other banks aimed at it',
        'requests' => 'Open blood requests',
        'units' => 'Units',
        'drives' => 'Blood drives',
    ];

    /** What a step's counts are called, when the step has settled. */
    private const COUNTS = [
        'attempts_cancelled' => ['cancelled', 'cancelled'],
        'attempts_retargeted' => ['moved to the bank\'s own inventory', 'moved to the bank\'s own inventory'],
        'requests_settled' => ['request cancelled', 'requests cancelled'],
        'slots_cancelled' => ['slot cancelled', 'slots cancelled'],
        'discarded' => ['unit discarded', 'units discarded'],
        'transferred_out' => ['unit transferred out of the system', 'units transferred out of the system'],
        'reservations_cleared' => ['reservation cleared', 'reservations cleared'],
        'returned_to_sender' => ['unit sent back to its sender', 'units sent back to their sender'],
        'drives_cancelled' => ['drive cancelled', 'drives cancelled'],
        'partnerships_removed' => ['partnership removed', 'partnerships removed'],
    ];

    public function __construct(
        private readonly FacilityDecommissioner $decommissioner,
        private readonly FacilityInFlight $inFlight,
    ) {}

    /** One paragraph on where the decommission stands, for the state it is in. */
    public function explanation(BsfVerified $facility, ?FacilityDecommission $run): string
    {
        $off = 'The facility is already off the network: its staff cannot sign in, and it is offered nowhere and gets no notices.';

        if ($run === null) {
            return 'There is no record of a decommission run for this facility, so nothing is under way. '.$off.' Reinstating returns its staff\'s access and its listing.';
        }

        return match ($run->status) {
            FacilityDecommissionStatus::Running => $this->underWay($run, $off),
            FacilityDecommissionStatus::Failed => $this->stopped($facility, $run, $off),
            FacilityDecommissionStatus::Completed => 'The decommission finished'.($run->finished_at === null ? '' : ' on '.$run->finished_at->format('M j, Y g:i A')).'. '
                .$off.' Everything it had in flight was settled, as the steps below say, and each unit, attempt, request and drive shows what happened in its own history. '
                .'Reinstating returns its staff\'s access and its listing and undoes none of it.',
        };
    }

    /**
     * Each step in the order it runs, with where it stands.
     *
     * @return list<array{key: string, label: string, state: string, detail: string}>
     */
    public function steps(?FacilityDecommission $run): array
    {
        $totals = $run?->totals ?? [];

        return collect($this->decommissioner->steps())
            ->map(fn (DecommissionStep $step): string => $step->key())
            ->map(function (string $key) use ($run, $totals): array {
                $done = $run?->status === FacilityDecommissionStatus::Completed || isset($totals[$key]);

                [$state, $detail] = match (true) {
                    $run === null => ['Not recorded', ''],
                    $done => ['Done', $this->settled($totals[$key] ?? [])],
                    $run->status === FacilityDecommissionStatus::Failed && $run->step === $key => ['Stopped here', 'Resume carries on from this step.'],
                    $run->status === FacilityDecommissionStatus::Running && $run->step === $key => ['Under way', ucfirst(self::DOING[$key] ?? $key).'.'],
                    default => ['Waiting', ''],
                };

                return ['key' => $key, 'label' => self::LABELS[$key] ?? ucfirst($key), 'state' => $state, 'detail' => $detail];
            })
            ->all();
    }

    /** What the facility had in flight when the decommission started, or null when that was not recorded. */
    public function inFlightWhenStarted(?FacilityDecommission $run): ?string
    {
        $counts = $run?->totals['in_flight_when_started'] ?? null;

        if (! is_array($counts)) {
            return null;
        }

        $lines = $this->inFlight->linesFor($counts);

        return $lines === [] ? 'Nothing was in flight.' : Str::of(implode('; ', $lines))->finish('.')->toString();
    }

    private function underWay(FacilityDecommission $run, string $off): string
    {
        $doing = $run->step === null
            ? 'It has not started yet: decommissions run one at a time, so it waits for the one before it to finish.'
            : 'It is now '.(self::DOING[$run->step] ?? "on the {$run->step} step").'.';

        return $off.' The rest is being settled in the background, one step at a time. '.$doing
            .' You are told when it finishes, or if it stops. Reinstating waits until it has finished.';
    }

    private function stopped(BsfVerified $facility, FacilityDecommission $run, string $off): string
    {
        $reason = filled($run->last_error) ? ' because: '.rtrim((string) $run->last_error, '.').'.' : '.';

        return $off.' The decommission stopped'.($run->step === null ? '' : " at the {$run->step} step").$reason
            .' Nothing was rolled back: what is already settled stays settled. Resume carries on from where it stopped and does only what is left.'
            .' Reinstating waits until it has finished. '.$this->inFlight->summary($facility);
    }

    /**
     * @param  array<string, mixed>  $counts
     */
    private function settled(array $counts): string
    {
        $parts = [];

        foreach ($counts as $what => $count) {
            if ((int) $count > 0 && isset(self::COUNTS[$what])) {
                [$one, $many] = self::COUNTS[$what];
                $parts[] = $count.' '.((int) $count === 1 ? $one : $many);
            }
        }

        return $parts === [] ? 'Nothing to settle.' : implode(', ', $parts).'.';
    }
}
