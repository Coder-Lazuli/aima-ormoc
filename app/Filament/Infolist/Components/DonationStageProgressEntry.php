<?php

namespace App\Filament\Infolist\Components;

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Support\Progression\ProgressionState;
use App\Support\Progression\ProgressionStep;
use Filament\Infolists\Components\Entry;
use Filament\Support\Icons\Heroicon;

/**
 * R4.1 — where a donation attempt sits in the fixed interview -> physical
 * examination -> checkup -> initial screening -> phlebotomy pipeline, and how
 * it ended.
 *
 * Filament 5.8 ships no native read-only steps/progress infolist component:
 * filament/infolists provides only CodeEntry, ColorEntry, IconEntry, ImageEntry,
 * KeyValueEntry, RepeatableEntry, TextEntry and ViewEntry, and the schemas
 * `Wizard` is a form component that needs a bound statePath, so it cannot stand
 * in as a display. This entry is therefore deliberately presentational — it
 * reads the attempt's `status` and emits badges. It holds no Livewire state,
 * issues no queries, and never infers progress from whether a staff name
 * happens to be recorded: `status` is the single source of truth.
 */
class DonationStageProgressEntry extends Entry
{
    protected string $view = 'filament.facility.infolist.donation-stage-progress-entry';

    /**
     * The R4.1 pipeline, in order.
     *
     * Labelled with the stage name rather than the status label, because the
     * status label ("Waiting checkup") describes the attempt's current queue
     * position rather than the step itself.
     *
     * @var list<array{label: string, status: DonationAttemptStatus}>
     */
    protected const PIPELINE = [
        ['label' => 'Interview', 'status' => DonationAttemptStatus::WaitingInterview, 'action' => DonationAction::PassedInterview, 'anchor' => 'stage-interview'],
        ['label' => 'Physical examination', 'status' => DonationAttemptStatus::WaitingExamination, 'action' => DonationAction::PassedPhysicalExamination, 'anchor' => 'stage-examination'],
        ['label' => 'Checkup', 'status' => DonationAttemptStatus::WaitingCheckup, 'action' => DonationAction::PassedCheckup, 'anchor' => 'stage-checkup'],
        ['label' => 'Initial screening', 'status' => DonationAttemptStatus::WaitingInitialScreening, 'action' => DonationAction::PassedInitialScreening, 'anchor' => 'stage-screening'],
        ['label' => 'Collection', 'status' => DonationAttemptStatus::WaitingPhlebotomy, 'action' => DonationAction::Donated, 'anchor' => 'stage-collection'],
    ];

    /**
     * The stage's own name, for surfaces that name one stage rather than show
     * them all — a queue row offering the work outstanding reads "Collection",
     * not "Open workflow".
     *
     * Null for a status the pipeline does not contain, which is every terminal
     * one: there is no stage left to name. Callers say what they mean in that
     * case rather than being handed a stage label for a finished visit.
     */
    public static function stageLabelFor(?DonationAttemptStatus $status): ?string
    {
        foreach (self::PIPELINE as $step) {
            if ($step['status'] === $status) {
                return $step['label'];
            }
        }

        return null;
    }

    /**
     * One entry per pipeline step, in order, for the shared progression list.
     *
     * A stage is **done** when the attempt has its entry on the timeline, **current** when the
     * attempt is open and waiting on it, and otherwise **upcoming** (still ahead) or **not
     * reached** (the attempt ended before it). Only a done stage links to the place on the page
     * that holds its record, and says when it happened.
     *
     * @return list<ProgressionStep>
     */
    public function steps(): array
    {
        $record = $this->getRecord();
        $status = $this->attemptStatus();
        $currentIndex = $this->currentStepIndex($status);
        $open = $status?->isOpen() ?? false;

        $entries = $record instanceof DonationAttempt
            ? $record->timeline->groupBy(fn ($entry) => $entry->action->value)
            : collect();

        $steps = [];

        foreach (self::PIPELINE as $index => $step) {
            $entry = $entries->get($step['action']->value)?->first();

            $state = match (true) {
                $entry !== null => ProgressionState::Done,
                $open && $index === $currentIndex => ProgressionState::Current,
                $open => ProgressionState::Upcoming,
                default => ProgressionState::NotReached,
            };

            $steps[] = new ProgressionStep(
                label: $step['label'],
                state: $state,
                note: match ($state) {
                    ProgressionState::Done => $entry->occured_at?->format('M j, Y g:i A'),
                    ProgressionState::Current => 'Waiting to be recorded',
                    ProgressionState::NotReached => 'Not reached',
                    ProgressionState::Upcoming => null,
                },
                anchor: $state === ProgressionState::Done ? $step['anchor'] : null,
            );
        }

        return $steps;
    }

    /**
     * The terminal branch, when the attempt has one. Null while the attempt is
     * still open, so an in-progress donation is not shown as having an outcome.
     *
     * @return array{label: string, icon: Heroicon, color: string} | null
     */
    public function outcome(): ?array
    {
        $status = $this->attemptStatus();

        if (($status === null) || $status->isOpen()) {
            return null;
        }

        return [
            'label' => $status->getLabel(),
            'icon' => $status->getIcon(),
            'color' => $status->getColor(),
        ];
    }

    /**
     * How far through the pipeline the attempt is. A terminal attempt has run
     * the whole chain, so it returns a count that places every step before the
     * end.
     */
    protected function currentStepIndex(?DonationAttemptStatus $status): int
    {
        if ($status === null) {
            return 0;
        }

        if (! $status->isOpen()) {
            return count(self::PIPELINE);
        }

        foreach (array_keys(self::PIPELINE) as $index) {
            if (self::PIPELINE[$index]['status'] === $status) {
                return $index;
            }
        }

        return 0;
    }

    protected function attemptStatus(): ?DonationAttemptStatus
    {
        $record = $this->getRecord();

        return $record instanceof DonationAttempt ? $record->status : null;
    }
}
