<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodBatchTimeline;
use App\Models\BloodUnitTimeline;
use App\Models\BsfVerified;
use App\Support\Progression\Progression;
use App\Support\Progression\ProgressionState;
use App\Support\Progression\ProgressionStep;
use Filament\Support\Icons\Heroicon;

/**
 * Where a batch of units stands between its sender and its receiver, as the facility looking at it sees it (not yet a
 * requirement: docs/agent-generated/batch-progression-paths.md is the table this follows).
 *
 * One line per batch: Created, Screen units, Hand to courier, Receive, or how it ended (Returned, Cancelled, Left the system).
 * A step the viewing facility does itself is a verb while not done and past tense once done; a step the other facility does is
 * in the past tense even while pending, with what it waits for in the note (so the sender sees Received and the receiver sees
 * Screened and Handed to courier). A step that did not happen is not shown. The step something waits on is current.
 *
 * Drawn from the batch's own events, its units' status, and the receipts written under the receiving facility; a unit in transit
 * leaves the batch only by receipt or return (R4.2.7), so what was handed over is what was received plus what came back.
 */
class BatchProgression
{
    private const TIME = 'M j, Y g:i A';

    public function for(BloodBatch $batch, bool $forSender): Progression
    {
        $batch->loadMissing('destination');

        $events = BloodBatchTimeline::query()->where('blood_batch_id', $batch->getKey())->orderBy('occured_at')->orderBy('id')->get();
        $event = fn (BloodBatchAction $action): ?BloodBatchTimeline => $events->last(fn (BloodBatchTimeline $entry): bool => $entry->action === $action);
        $at = fn (?BloodBatchTimeline $entry): ?string => $entry?->occured_at?->format(self::TIME);

        $created = $this->step('Created', ProgressionState::Done, $at($event(BloodBatchAction::Created)));
        $destination = $batch->destination?->display_name;
        $receiverId = BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->value('id');

        if ($batch->status === BloodBatchStatus::Cancelled) {
            return new Progression(
                [$created, $this->step('Cancelled', ProgressionState::Done, $this->note('No unit is left in it', $at($event(BloodBatchAction::Cancelled))))],
                $this->outcome('Cancelled', BloodBatchStatus::Cancelled->getIcon(), BloodBatchStatus::Cancelled->getColor()),
            );
        }

        if ($batch->status === BloodBatchStatus::Open) {
            return new Progression([$created, ...$this->beforeTheCourier($batch, $forSender, $receiverId !== null, $destination)]);
        }

        $dispatched = $event(BloodBatchAction::Dispatched);
        $handed = (int) ($dispatched?->details['units'] ?? $batch->handedOffUnits()->count());
        $steps = [
            $created,
            $this->step('Screened', ProgressionState::Done),
            $this->step('Handed to courier', ProgressionState::Done, $this->note($this->units($handed), $at($dispatched))),
        ];

        // A batch for a facility outside the network is closed at the handoff, with no receipt to wait for.
        if ($receiverId === null) {
            $steps[2] = $this->step('Handed to courier', ProgressionState::Done, $this->note('Left the system', $at($dispatched)));

            return new Progression($steps, $this->outcome('Left the system', BloodUnitStatus::TransferredOutOfSystem->getIcon(), BloodUnitStatus::TransferredOutOfSystem->getColor()));
        }

        [$received, $receivedAt] = $this->received($batch, (int) $receiverId);
        $returned = $event(BloodBatchAction::Returned);

        if ($batch->status === BloodBatchStatus::InTransit) {
            $steps[] = $this->step(
                $forSender ? 'Received' : 'Receive',
                ProgressionState::Current,
                $received > 0 || ! $forSender ? "{$received} of {$handed} received" : 'Waiting for '.$destination,
            );

            return new Progression($steps);
        }

        if ($returned !== null) {
            if ($received > 0) {
                $steps[] = $this->step('Received', ProgressionState::Done, $this->note("{$received} of {$handed} received", $receivedAt));
            }

            $back = (int) ($returned->details['units'] ?? max($handed - $received, 0));
            $steps[] = $this->step('Returned', ProgressionState::Done, $this->note($forSender ? $this->units($back).' returned to stock' : $this->units($back).' returned to the sender', $at($returned)));

            return new Progression($steps, $this->outcome('Returned', BloodBatchAction::Returned->getIcon(), BloodBatchAction::Returned->getColor()));
        }

        $steps[] = $this->step('Received', ProgressionState::Done, $this->note("{$received} of {$handed} received", $receivedAt));

        return new Progression($steps, $this->outcome('Received', BloodBatchStatus::Closed->getIcon(), BloodBatchStatus::Closed->getColor()));
    }

    /**
     * An open batch: waiting for the units' screening, or ready for the courier, and the receipt ahead.
     *
     * @return list<ProgressionStep>
     */
    private function beforeTheCourier(BloodBatch $batch, bool $forSender, bool $inNetwork, ?string $destination): array
    {
        $total = $batch->units()->count();
        $waiting = $batch->waitingUnitCount();
        $steps = [];

        if ($waiting > 0 || $total === 0) {
            $steps[] = $this->step(
                $forSender ? 'Screen units' : 'Screened',
                ProgressionState::Current,
                $total === 0 ? 'No unit in it yet' : "{$waiting} of {$total} still in screening",
            );
        } else {
            $steps[] = $this->step('Screened', ProgressionState::Done, $total === 1 ? 'The unit is stored' : "All {$total} are stored");
        }

        $ready = $waiting === 0 && $total > 0;
        $steps[] = $forSender
            ? $this->step('Hand to courier', $ready ? ProgressionState::Current : ProgressionState::Upcoming, $ready ? 'Ready' : null)
            : $this->step('Handed to courier', $ready ? ProgressionState::Current : ProgressionState::Upcoming, 'Waiting for the sender');

        if ($inNetwork) {
            $steps[] = $forSender
                ? $this->step('Received', ProgressionState::Upcoming, 'Waiting for '.$destination)
                : $this->step('Receive', ProgressionState::Upcoming);
        }

        return $steps;
    }

    /**
     * The units the receiving facility has taken in from the batch, and when the last one was: each is the unit's own stored entry
     * written with the batch under the receiver (the same entry under the sender is a return).
     *
     * @return array{0: int, 1: string|null}
     */
    private function received(BloodBatch $batch, int $receiverId): array
    {
        $entries = BloodUnitTimeline::query()
            ->where('batch_id', $batch->getKey())
            ->where('action', BloodUnitAction::Stored->value)
            ->where('bsf_verified_id_at_time', $receiverId)
            ->notVoided();

        return [
            (int) (clone $entries)->distinct()->count('blood_id'),
            (clone $entries)->orderByDesc('occured_at')->first()?->occured_at?->format(self::TIME),
        ];
    }

    private function units(int $count): string
    {
        return $count === 1 ? '1 unit' : "{$count} units";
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
    private function outcome(string $label, Heroicon $icon, string $color): array
    {
        return ['label' => $label, 'icon' => $icon, 'color' => $color];
    }
}
