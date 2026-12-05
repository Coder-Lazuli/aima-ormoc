<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.8 — the backdated-correction mechanism, shared with R4.2.6.
 *
 * R4.2.6's own criteria say its late-recorded return "reuses the same
 * voided_at/voided_by mechanism as R4.2.8", so both requirements correct the
 * record the same way and neither gets its own copy of this logic.
 *
 * Two rules hold everywhere in here. A correction never deletes: the erroneous
 * row is voided, so the log keeps the fact that a mistake was made and later
 * corrected. And the unit's status is never hand-set by a correction — it is
 * recomputed from whichever surviving event happened last.
 *
 * blood_unit_timeline carries no status column, so that recompute has to derive
 * the status from the event itself. Only the actions R4.2's consolidated table
 * states without qualification can be resolved that way; the creation actions
 * cannot, because their target status is whatever the creating staff decision
 * chose. See `resolveStatus()` for why that is safe rather than merely lucky.
 */
class BloodUnitTimelineCorrection
{
    /**
     * R4.2.8: "`blood_units.status` is recomputed from the chronologically last
     * non-voided event."
     *
     * The version is bumped like any other write, so a correction racing
     * another writer on the same unit is still caught by the OCC check at the
     * call site.
     */
    public function recomputeStatus(BloodUnit $unit): BloodUnit
    {
        $last = $unit->timeline()
            ->notVoided()
            ->orderByDesc('occured_at')
            ->orderByDesc('id')
            ->first();

        $status = $last === null
            ? null
            : $this->resolveStatus($last->action);

        // No surviving event, or one whose target cannot be derived. The status
        // is left exactly as it stands rather than guessed at: inventing a
        // value here would be a silent data change, and the caller can still
        // see that the recompute had nothing to work with.
        if ($status === null) {
            return $unit;
        }

        if ($unit->status === $status) {
            return $unit;
        }

        $unit->update([
            'status' => $status,
            'version' => $unit->version + 1,
        ]);

        return $unit;
    }

    /**
     * The status a surviving event leaves the unit in.
     *
     * Each of these is a single row in R4.2's consolidated table whose target
     * is stated without reference to the unit's prior status, so the mapping is
     * absolute and a recompute cannot depend on the order it happens to run in.
     *
     * The four creation actions (ADDED, COLLECTED, PROCESSED_FROM_WHOLE_BLOOD,
     * ALIQUOTED_FROM_PARENT) are deliberately absent. Their target is a staff
     * decision made by the creating action — COLLECTED lands on PROCESSING or
     * QUARANTINED, ALIQUOTED_FROM_PARENT inherits its parent's status — so the
     * timeline row alone does not carry the answer. That is also why they can
     * never be the row this method lands on: a correction voids an erroneous
     * event and inserts the accurate ones after it, so the latest surviving
     * event is always later in time than the unit's own creation.
     */
    public function resolveStatus(BloodUnitAction $action): ?BloodUnitStatus
    {
        return match ($action) {
            BloodUnitAction::PassedScreening,
            BloodUnitAction::ReturnedUnopened,
            BloodUnitAction::PassedCrossmatching,
            BloodUnitAction::FailedCrossmatching,
            BloodUnitAction::Reserved,
            BloodUnitAction::ReservationCleared,
            BloodUnitAction::Stored => BloodUnitStatus::Stored,

            BloodUnitAction::Issued => BloodUnitStatus::Issued,

            // R4.2.6: ISSUED_UNRETURNED is absent on purpose, like the creation
            // actions above. The lapse writes no row, so it is never a row this
            // can land on - a correction instead overwrites the status through
            // the RETURNED_UNOPENED entry it inserts.

            BloodUnitAction::FailedScreening,
            BloodUnitAction::Expired => BloodUnitStatus::ToDiscard,

            BloodUnitAction::Discarded => BloodUnitStatus::Discarded,

            // TRANSFERRED is one action with two possible outcomes, so its
            // target is not derivable from the row alone. Left null rather than
            // guessed; a correction over a transfer would need the destination
            // recorded on the row to resolve.
            // MOVED, like TRANSFERRED, is no answer by itself: a unit in a batch may be stored or still in screening.
            BloodUnitAction::Transferred,
            BloodUnitAction::Moved,
            BloodUnitAction::Added,
            BloodUnitAction::Collected,
            BloodUnitAction::ProcessedToComponent,
            BloodUnitAction::ProcessedFromWholeBlood,
            BloodUnitAction::Aliquoted,
            BloodUnitAction::AliquotedFromParent => null,
        };
    }

    /**
     * R4.2.8: "A unit can be EXPIRED/DISCARDED without other prerequisites, as
     * long as it was already added to the system" — so the only precondition a
     * correction adds is that physical disposal has not been confirmed yet.
     */
    public function assertCorrectable(BloodUnit $unit): void
    {
        if ($this->isCorrectable($unit)) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => 'This blood unit has been confirmed discarded, so its history can no longer be corrected.',
        ]);
    }

    /**
     * The same question as assertCorrectable(), as a predicate, so the correction
     * surface can hide itself for a unit whose disposal is already on file
     * rather than letting staff open a form that will only refuse.
     */
    public function isCorrectable(BloodUnit $unit): bool
    {
        return ! $unit->timeline()
            ->notVoided()
            ->where('action', BloodUnitAction::Discarded)
            ->exists();
    }
}
