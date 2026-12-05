<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Support\Progression\ProgressionState;
use App\Support\Progression\ProgressionStep;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What UnitProgression reads about one unit: the entries of this facility's own custody (R7.4, voided ones left out), in order,
 * and what they and the unit's present state say about how it began and what it is set aside for.
 */
final class UnitProgressionFacts
{
    private const TIME = 'M j, Y g:i A';

    /**
     * @param  Collection<int, BloodUnitTimeline>  $entries
     */
    public function __construct(
        private readonly BloodUnit $unit,
        private readonly Collection $entries,
        private readonly int $facilityId,
    ) {}

    public function first(BloodUnitAction ...$actions): ?BloodUnitTimeline
    {
        return $this->entries->first(fn (BloodUnitTimeline $entry): bool => in_array($entry->action, $actions, true));
    }

    public function last(BloodUnitAction ...$actions): ?BloodUnitTimeline
    {
        return $this->entries->last(fn (BloodUnitTimeline $entry): bool => in_array($entry->action, $actions, true));
    }

    public function at(?BloodUnitTimeline $entry): ?string
    {
        return $entry?->occured_at?->format(self::TIME);
    }

    /**
     * How the unit came to this facility's history, one done step: collected here, made by processing, split from a unit, added
     * from outside, or received. A unit whose beginning this facility cannot see has none.
     *
     * @return list<ProgressionStep>
     */
    public function head(): array
    {
        $step = fn (string $label, ?BloodUnitTimeline $entry, ?string $detail = null): array => [new ProgressionStep(
            $label,
            ProgressionState::Done,
            collect([$detail, $this->at($entry)])->filter(fn (?string $part): bool => filled($part))->implode(' · ') ?: null,
        )];

        return match (true) {
            ($added = $this->first(BloodUnitAction::Added)) !== null => $step('Added', $added),
            ($split = $this->first(BloodUnitAction::AliquotedFromParent)) !== null => $step('Split', $split, 'Split from a unit'),
            ($made = $this->first(BloodUnitAction::ProcessedFromWholeBlood)) !== null => $step('Processed', $made, 'Made from whole blood'),
            ($collected = $this->first(BloodUnitAction::Collected)) !== null => $step('Collected', $collected),
            $this->entries->first()?->action === BloodUnitAction::Stored => $step('Received', $this->entries->first()),
            default => [],
        };
    }

    /** Added, split and received units start stored: they have no screening result of their own to wait for. */
    public function startsStored(): bool
    {
        return $this->first(BloodUnitAction::Added, BloodUnitAction::AliquotedFromParent) !== null
            || (! $this->hasOrigin() && $this->entries->first()?->action === BloodUnitAction::Stored);
    }

    /** Whether the donation's passing result is on this unit's history here. */
    public function wasScreened(): bool
    {
        return ! $this->startsStored() && $this->last(BloodUnitAction::PassedScreening) !== null;
    }

    public function wasStored(): bool
    {
        return $this->startsStored() || $this->last(BloodUnitAction::PassedScreening) !== null;
    }

    /**
     * What the unit is set aside for now: 'patient' (linked to this facility's own request), 'facility' (in a batch for another
     * facility, for its stock or its request) or 'none'.
     */
    public function route(): string
    {
        $ownRequest = (int) ($this->unit->requestUnit?->request?->from_verified_bsf_id) === $this->facilityId;

        return match (true) {
            $this->unit->request_unit_id !== null && $ownRequest => 'patient',
            $this->unit->batch_id !== null => 'facility',
            default => 'none',
        };
    }

    /** The entry that set the unit aside as it is now: the last reservation since the last time one was cleared. */
    public function reservation(): ?BloodUnitTimeline
    {
        $current = null;

        foreach ($this->entries as $entry) {
            $current = match ($entry->action) {
                BloodUnitAction::Reserved, BloodUnitAction::Moved => $entry,
                BloodUnitAction::ReservationCleared => null,
                default => $current,
            };
        }

        return $current;
    }

    /** When the unit was crossmatched compatible with the patient of the request it is linked to, or null. */
    public function crossmatchPassedAt(BloodUnitCrossmatch $crossmatch): ?Carbon
    {
        $requestId = $this->unit->request_id ?? $this->unit->requestUnit?->blood_request_id;

        return $requestId === null ? null : $crossmatch->resultAt($this->unit, (string) $requestId, BloodUnitAction::PassedCrossmatching);
    }

    private function hasOrigin(): bool
    {
        return $this->first(BloodUnitAction::Collected, BloodUnitAction::ProcessedFromWholeBlood, BloodUnitAction::AliquotedFromParent, BloodUnitAction::Added) !== null;
    }
}
