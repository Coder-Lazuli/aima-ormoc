<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Support\Progression\Progression;
use App\Support\Progression\ProgressionState;
use App\Support\Progression\ProgressionStep;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * Where a blood unit stands on the way from collection to issue, as the facility holding it can see it (not yet a requirement:
 * docs/agent-generated/unit-progression-paths.md is the table this follows).
 *
 * One line per unit: a head fixed by how the unit came to be (collected, made by processing, split from a unit, added from
 * outside, received), then what happens to it from storage on, fixed by what it is doing now. A stored unit is expected to go to a
 * patient of the facility, so Reserve for patient, Crossmatch and Issue are the steps ahead until the unit takes another route.
 * A step not done yet is a verb, as a button says it; once done it is in the past tense, with what happened in the note.
 * A step is current only when something is already waiting on the facility for this unit; a free stored unit has none.
 *
 * Drawn from this facility's own timeline (R7.4) and the unit's present state, never from a unit's markers (R4.2.4: only
 * Passed or Failed). A unit that expired or failed screening keeps only the steps that happened and ends in Discard.
 */
class UnitProgression
{
    private const TIME = 'M j, Y g:i A';

    public function __construct(private readonly BloodUnitCrossmatch $crossmatch) {}

    public function for(BloodUnit $unit, int $facilityId): Progression
    {
        $unit->loadMissing(['batch.destination', 'requestUnit.request']);

        $entries = BloodUnitTimeline::query()
            ->where('blood_id', $unit->getKey())
            ->visibleToFacility($facilityId)
            ->notVoided()
            ->orderBy('occured_at')
            ->orderBy('id')
            ->get();

        $facts = new UnitProgressionFacts($unit, $entries, $facilityId);

        return match (true) {
            in_array($unit->status, [BloodUnitStatus::ToDiscard, BloodUnitStatus::Discarded], true) => $this->discarded($unit, $facts),
            $unit->status === BloodUnitStatus::Processing, $unit->status === BloodUnitStatus::ProcessedToComponent => $this->processed($unit, $facts),
            default => $this->inStockOrBefore($unit, $facts),
        };
    }

    /** A whole-blood unit that is being processed, or was: the line ends here, its components are the Derived units tab. */
    private function processed(BloodUnit $unit, UnitProgressionFacts $facts): Progression
    {
        $steps = $facts->head();

        if ($unit->status === BloodUnitStatus::Processing) {
            $steps[] = $this->step('Process', ProgressionState::Current, 'Waiting to be recorded');

            return new Progression($steps);
        }

        $made = BloodUnit::query()->where('parent_id', $unit->getKey())->count();
        $steps[] = $this->step('Processed', ProgressionState::Done, $this->note($made === 1 ? 'Made 1 component' : "Made {$made} components", $facts->at($facts->last(BloodUnitAction::ProcessedToComponent))));

        return new Progression($steps, $this->outcome(BloodUnitStatus::ProcessedToComponent));
    }

    /** The unit expired or failed screening: the steps that happened, then the cause, then Discard (or Discarded once confirmed). */
    private function discarded(BloodUnit $unit, UnitProgressionFacts $facts): Progression
    {
        $steps = $facts->head();
        $failed = $facts->last(BloodUnitAction::FailedScreening);
        $expired = $facts->last(BloodUnitAction::Expired);
        $discarded = $facts->last(BloodUnitAction::Discarded);

        if ($failed !== null) {
            $steps[] = $this->step('Screened', ProgressionState::Done, $this->note('Failed', $facts->at($failed)));
        } else {
            if ($facts->wasScreened()) {
                $steps[] = $this->step('Screened', ProgressionState::Done, $this->note('Passed', $facts->at($facts->last(BloodUnitAction::PassedScreening))));
            }

            if ($expired !== null) {
                $steps[] = $this->step('Expired', ProgressionState::Done, $this->note(
                    $facts->wasStored() ? 'Past its expiration' : 'Past the donation\'s expiration with no screening result',
                    $facts->at($expired),
                ));
            }
        }

        if ($unit->status === BloodUnitStatus::Discarded) {
            $reason = trim((string) $discarded?->notes);
            $steps[] = $this->step('Discarded', ProgressionState::Done, $this->note($reason === '' ? null : $reason, $facts->at($discarded)));

            return new Progression($steps, $this->outcome(BloodUnitStatus::Discarded));
        }

        $steps[] = $this->step('Discard', ProgressionState::Current, 'Waiting for the disposal to be confirmed');

        return new Progression($steps);
    }

    /** Waiting for the screening result, stored, set aside, handed over, issued or out of the system. */
    private function inStockOrBefore(BloodUnit $unit, UnitProgressionFacts $facts): Progression
    {
        $steps = $facts->head();
        $route = $facts->route();
        $reservedAt = $facts->at($facts->reservation());
        $destination = $unit->batch?->destination?->full_name;

        if ($unit->status === BloodUnitStatus::Quarantined) {
            // Reserved at collection or at processing, before the result is in.
            if ($route !== 'none') {
                $steps[] = $this->reservedStep($route, $reservedAt, $destination);
            }

            $steps[] = $this->step('Screen unit', ProgressionState::Current, 'Waiting for the result');

            return new Progression([...$steps, ...$this->ahead($route, $destination)]);
        }

        if ($facts->wasScreened()) {
            $steps[] = $this->step('Screened', ProgressionState::Done, $this->note('Passed', $facts->at($facts->last(BloodUnitAction::PassedScreening))));
        }

        return match ($unit->status) {
            BloodUnitStatus::InTransit => $this->handedOver($steps, $facts, $route, $reservedAt, $destination),
            BloodUnitStatus::TransferredOutOfSystem => $this->leftTheSystem($steps, $facts, $route, $reservedAt, $destination),
            BloodUnitStatus::Issued, BloodUnitStatus::IssuedUnreturned => $this->issued($steps, $unit, $facts),
            default => $this->stored($steps, $unit, $facts, $route, $reservedAt, $destination),
        };
    }

    /**
     * @param  list<ProgressionStep>  $steps
     */
    private function stored(array $steps, BloodUnit $unit, UnitProgressionFacts $facts, string $route, ?string $reservedAt, ?string $destination): Progression
    {
        if ($route === 'facility') {
            $steps[] = $this->reservedStep($route, $reservedAt, $destination);
            $steps[] = $this->step('Hand to courier', ProgressionState::Current, 'Ready for pickup');
            $steps[] = $this->step('Received', ProgressionState::Upcoming, $this->waitingFor($destination));

            return new Progression($steps);
        }

        if ($route === 'patient') {
            $steps[] = $this->reservedStep($route, $reservedAt, $destination);
            $passedAt = $facts->crossmatchPassedAt($this->crossmatch);

            if ($passedAt !== null) {
                $steps[] = $this->step('Crossmatched', ProgressionState::Done, $this->note('Compatible', $passedAt->format(self::TIME)));
                $steps[] = $this->step('Issue', ProgressionState::Current, 'Ready to issue');
            } else {
                $steps[] = $this->step('Crossmatch', ProgressionState::Current, 'Not crossmatched yet');
                $steps[] = $this->step('Issue', ProgressionState::Upcoming);
            }

            return new Progression($steps);
        }

        // Free stock: the default path ahead, and nothing waiting.
        return new Progression([...$steps, ...$this->ahead('none', null)]);
    }

    /**
     * @param  list<ProgressionStep>  $steps
     */
    private function handedOver(array $steps, UnitProgressionFacts $facts, string $route, ?string $reservedAt, ?string $destination): Progression
    {
        if ($route === 'facility') {
            $steps[] = $this->reservedStep($route, $reservedAt, $destination);
        }

        $steps[] = $this->step('Handed to courier', ProgressionState::Done, $facts->at($facts->last(BloodUnitAction::Transferred)));
        $steps[] = $this->step('Received', ProgressionState::Current, $this->waitingFor($destination));

        return new Progression($steps);
    }

    /**
     * @param  list<ProgressionStep>  $steps
     */
    private function leftTheSystem(array $steps, UnitProgressionFacts $facts, string $route, ?string $reservedAt, ?string $destination): Progression
    {
        if ($route !== 'none') {
            $steps[] = $this->reservedStep($route, $reservedAt, $destination);
        }

        $steps[] = $this->step('Handed to courier', ProgressionState::Done, $this->note('Left the system', $facts->at($facts->last(BloodUnitAction::Transferred))));

        return new Progression($steps, [
            'label' => 'Left the system',
            'icon' => BloodUnitStatus::TransferredOutOfSystem->getIcon(),
            'color' => BloodUnitStatus::TransferredOutOfSystem->getColor(),
        ]);
    }

    /**
     * Issued is the end of the line: a unit that comes back is in stock again and its line reopens.
     *
     * @param  list<ProgressionStep>  $steps
     */
    private function issued(array $steps, BloodUnit $unit, UnitProgressionFacts $facts): Progression
    {
        $steps[] = $this->reservedStep('patient', $facts->at($facts->reservation()), null);
        $passedAt = $facts->crossmatchPassedAt($this->crossmatch);

        // The skip is recorded only in the entry's own text, so it is read as "issued with no passed result on file".
        $steps[] = $passedAt !== null
            ? $this->step('Crossmatched', ProgressionState::Done, $this->note('Compatible', $passedAt->format(self::TIME)))
            : $this->step('Crossmatch skipped', ProgressionState::Done, 'Emergency issue');

        $steps[] = $this->step('Issued', ProgressionState::Done, $facts->at($facts->last(BloodUnitAction::Issued)));

        return new Progression($steps, $this->outcome(BloodUnitStatus::Issued));
    }

    /**
     * The steps still ahead for a unit not yet at its route: the default path to a patient of the facility, or the way out to another.
     *
     * @return list<ProgressionStep>
     */
    private function ahead(string $route, ?string $destination): array
    {
        return match ($route) {
            'facility' => [
                $this->step('Hand to courier', ProgressionState::Upcoming),
                $this->step('Received', ProgressionState::Upcoming, $this->waitingFor($destination)),
            ],
            'patient' => [
                $this->step('Crossmatch', ProgressionState::Upcoming),
                $this->step('Issue', ProgressionState::Upcoming),
            ],
            default => [
                $this->step('Reserve for patient', ProgressionState::Upcoming),
                $this->step('Crossmatch', ProgressionState::Upcoming),
                $this->step('Issue', ProgressionState::Upcoming),
            ],
        };
    }

    private function reservedStep(string $route, ?string $at, ?string $destination): ProgressionStep
    {
        return $route === 'facility'
            ? $this->step('Set aside for facility', ProgressionState::Done, $this->note($destination, $at))
            : $this->step('Reserved for patient', ProgressionState::Done, $at);
    }

    /** The receiving is the other facility's step, so it reads in the past tense while it waits, with who it waits for. */
    private function waitingFor(?string $destination): ?string
    {
        return $destination === null ? null : 'Waiting for '.$destination;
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
    private function outcome(BloodUnitStatus $status): array
    {
        return ['label' => $status->getLabel(), 'icon' => $status->getIcon(), 'color' => $status->getColor()];
    }
}
