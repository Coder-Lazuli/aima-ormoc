<?php

namespace App\Services\BloodRequests;

use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\RequestUnitTimeline;
use App\Services\BloodUnits\BloodUnitCrossmatch;
use App\Support\Progression\Progression;
use App\Support\Progression\ProgressionState;
use App\Support\Progression\ProgressionStep;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * Where a blood request stands, for the facility that made it (not yet a requirement:
 * docs/agent-generated/request-progression-paths.md is the table this follows).
 *
 * A request is made of slots that move on their own, so this is one line with a count on each step, not a path: Requested, Assign
 * units, Units on site, Crossmatch units, Issue units. N is every slot that is not cancelled, pending ones included, and a step is
 * done only when all N have reached it; the first step not done is current, and a later step with some progress stays upcoming with
 * its count. A request for an unverified facility's patient has no crossmatch or issue: its slots end handed to the courier.
 *
 * Drawn from the slots' status (the request's own derived status uses the same), the crossmatch on file for each slot's unit and the
 * request's patient (wherever the unit is held now, R4.2.5), and the slots' entries for the times. Nothing is stored.
 */
class RequestProgression
{
    private const TIME = 'M j, Y g:i A';

    public function __construct(private readonly BloodUnitCrossmatch $crossmatch) {}

    public function for(BloodRequest $request): Progression
    {
        $slots = $request->units()->with('assignedBloodUnit')->get();
        $active = $slots->reject(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Cancelled);
        $cancelled = $slots->count() - $active->count();
        $entries = RequestUnitTimeline::query()->where('blood_request_id', $request->getKey())->whereNotNull('request_unit_id')->orderBy('occured_at')->orderBy('id')->get();

        $requested = $this->step('Requested', ProgressionState::Done, $this->note(
            $this->units($slots->count()).' asked'.($cancelled > 0 ? ", {$cancelled} cancelled" : ''),
            $request->requested_at?->format(self::TIME),
        ));

        $steps = $request->from_unverified_bsf_id !== null
            ? $this->paperSteps($request, $active, $entries)
            : $this->steps($request, $active, $entries);

        if ($request->status === BloodRequestStatus::Cancelled) {
            $issued = $active->filter(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Issued)->count();
            $detail = $issued > 0 ? "{$issued} of {$slots->count()} issued, {$cancelled} cancelled" : $this->units($cancelled, 'slot').' cancelled';
            $ended = $this->step('Cancelled', ProgressionState::Done, $this->note($detail, $this->at($this->last($entries, RequestUnitAction::RequesterCancelled, RequestUnitAction::SenderCancelled, RequestUnitAction::DonorFailed))));

            return new Progression([$requested, ...($active->isEmpty() ? [] : $steps), $ended], $this->outcome(BloodRequestStatus::Cancelled));
        }

        return new Progression([$requested, ...$steps], $request->status === BloodRequestStatus::Done
            ? ($request->from_unverified_bsf_id !== null
                ? ['label' => 'Left the system', 'icon' => Heroicon::OutlinedArrowUturnRight, 'color' => 'primary']
                : $this->outcome(BloodRequestStatus::Done))
            : null);
    }

    /**
     * @param  Collection<int, BloodRequestUnit>  $active
     * @param  Collection<int, RequestUnitTimeline>  $entries
     * @return list<ProgressionStep>
     */
    private function steps(BloodRequest $request, Collection $active, Collection $entries): array
    {
        $total = $active->count();
        $assigned = $active->filter(fn (BloodRequestUnit $slot): bool => ! $slot->status->isOpenForMatch())->count();
        $onSite = $active->filter(fn (BloodRequestUnit $slot): bool => $slot->status->isOnSiteOrLater())->count();
        $issued = $active->filter(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Issued)->count();

        // A slot is past the crossmatch when its unit has a passed result for the request's patient, or when it was issued without
        // one (the emergency skip, which is written only in the issue entry's text, so it is read as "issued with no passed result").
        $passedAt = collect();
        $skipped = 0;

        foreach ($active as $slot) {
            $at = $slot->assignedBloodUnit === null ? null : $this->crossmatch->resultAt($slot->assignedBloodUnit, (string) $request->getKey(), BloodUnitAction::PassedCrossmatching);

            if ($at !== null) {
                $passedAt->push($at);
            } elseif ($slot->status === RequestUnitStatus::Issued) {
                $skipped++;
            }
        }

        $crossmatched = $passedAt->count() + $skipped;
        $waiting = $request->ongoingAttempts()->count();

        $lastCrossmatch = $passedAt->max()?->format(self::TIME);

        // [done?, not-done label, done label, note when not done, note when done]
        $stages = [
            [$assigned === $total, 'Assign units', 'Units assigned',
                $this->note(($total - $assigned)." of {$total} slots still need a unit", $waiting > 0 ? $this->units($waiting, 'donation').' ongoing' : null),
                $this->note("All {$total} have a unit", $this->at($this->last($entries, RequestUnitAction::ScreeningUnit)))],
            [$onSite === $total, 'Units on site', 'Units on site',
                "{$onSite} of {$total} on site",
                $this->note("{$onSite} of {$total} on site", $this->at($this->last($entries, RequestUnitAction::MarkedOnSite)))],
            [$crossmatched === $total, 'Crossmatch units', 'Units crossmatched',
                $this->note("{$crossmatched} of {$total} crossmatched", $skipped > 0 ? "{$skipped} skipped (emergency)" : null),
                $this->note("{$crossmatched} of {$total} crossmatched".($skipped > 0 ? ", {$skipped} skipped (emergency)" : ''), $lastCrossmatch)],
            [$issued === $total, 'Issue units', 'Units issued',
                "{$issued} of {$total} issued",
                $this->note("{$issued} of {$total} issued", $this->at($this->last($entries, RequestUnitAction::Issued)))],
        ];

        return $this->line($stages);
    }

    /**
     * A request for an unverified facility's patient: the units are handed to the courier and leave the system, so there is no
     * stay on site, crossmatch or issue.
     *
     * @param  Collection<int, BloodRequestUnit>  $active
     * @param  Collection<int, RequestUnitTimeline>  $entries
     * @return list<ProgressionStep>
     */
    private function paperSteps(BloodRequest $request, Collection $active, Collection $entries): array
    {
        $total = $active->count();
        $assigned = $active->filter(fn (BloodRequestUnit $slot): bool => ! $slot->status->isOpenForMatch())->count();
        $gone = $active->filter(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::TransferredOutOfSys)->count();

        return $this->line([
            [$assigned === $total, 'Assign units', 'Units assigned',
                ($total - $assigned)." of {$total} slots still need a unit",
                $this->note("All {$total} have a unit", $this->at($this->last($entries, RequestUnitAction::ScreeningUnit)))],
            [$gone === $total, 'Units handed to courier', 'Units handed to courier',
                "{$gone} of {$total} left the system",
                $this->note("{$gone} of {$total} left the system", $this->at($this->last($entries, RequestUnitAction::SentForTransit)))],
        ]);
    }

    /**
     * The steps of a line, the first one not done current and the ones after it upcoming.
     *
     * @param  list<array{0: bool, 1: string, 2: string, 3: string|null, 4: string|null}>  $stages
     * @return list<ProgressionStep>
     */
    private function line(array $stages): array
    {
        $current = false;
        $steps = [];

        foreach ($stages as [$done, $verb, $past, $pending, $finished]) {
            if ($done) {
                $steps[] = $this->step($past, ProgressionState::Done, $finished);

                continue;
            }

            $steps[] = $this->step($verb, $current ? ProgressionState::Upcoming : ProgressionState::Current, $pending);
            $current = true;
        }

        return $steps;
    }

    /** @param  Collection<int, RequestUnitTimeline>  $entries */
    private function last(Collection $entries, RequestUnitAction ...$actions): ?RequestUnitTimeline
    {
        return $entries->last(fn (RequestUnitTimeline $entry): bool => in_array($entry->action, $actions, true));
    }

    private function at(?RequestUnitTimeline $entry): ?string
    {
        return $entry?->occured_at?->format(self::TIME);
    }

    private function units(int $count, string $noun = 'unit'): string
    {
        return $count === 1 ? "1 {$noun}" : "{$count} {$noun}s";
    }

    private function step(string $label, ProgressionState $state, ?string $note = null): ProgressionStep
    {
        return new ProgressionStep($label, $state, $note);
    }

    /** A line of small text: what happened, then when. */
    private function note(?string $detail, ?string $time): ?string
    {
        return collect([$detail, $time])->filter(fn (?string $part): bool => filled($part))->implode(' · ') ?: null;
    }

    /** @return array{label: string, icon: Heroicon, color: string} */
    private function outcome(BloodRequestStatus $status): array
    {
        return ['label' => $status->getLabel(), 'icon' => $status->getIcon(), 'color' => $status->getColor()];
    }
}
