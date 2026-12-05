<?php

namespace App\Services;

use App\Enums\BloodDriveAction;
use App\Models\BloodDrive;
use App\Models\BloodDriveTimeline;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use LogicException;

/**
 * R5.3 - the one place a `blood_drive_timeline` row is written.
 *
 * R5.3-TAC5 puts every mutating drive action in this table "in the same
 * transaction as the underlying change", and there are nine such actions across
 * five call sites. Writing the row from each of them would mean nine chances to
 * forget one, so the shape is centralised here: every action supplies its own
 * wording and the partner it concerns, and this class owns the three rules that
 * are the requirement's rather than the caller's.
 *
 * The three rules, all enforced rather than documented:
 *
 * 1. **`partner_bsf_id` on exactly four actions** (R5.3-TAC9). Passing one for
 *    any other action throws rather than silently storing a column the
 *    partner-visibility rule (R5.3-TAC10) would then never read.
 * 2. **`recorded_by` is the acting staff member** (R5.3-TAC7). The one system
 *    variant is a decommission (R3.1), which cancels the facility's drives and
 *    takes it off others' with no staff member to name.
 * 3. **The description is system-generated** (the column comment), so callers
 *    pass nothing for it.
 *
 * Visibility is not here. R5.3-TAC10's rule is a *query* concern and belongs on
 * the model as a local scope, beside the other three timeline scoping rules
 * R7.5-TAC8 reuses - see `BloodDriveTimeline::scopeVisibleTo()`.
 *
 * No transaction is opened here. The requirement's "same transaction" is the
 * caller's to own - each action already wraps its mutation and this call in one
 * `DB::transaction`, and a nested one here would hide a rollback rather than
 * enforce it.
 */
class BloodDriveTimelineRecorder
{
    /**
     * @param  string|null  $description  Null uses the action's own label.
     * @param  BsfVerified|null  $partner  The partner facility this row is
     *                                     about. Permitted only on the four
     *                                     actions R5.3-TAC9 names.
     *
     * @throws LogicException when a partner is passed for an action that may not carry one
     */
    public function record(
        BloodDrive $drive,
        BloodDriveAction $action,
        ?BsfStaffAccount $actor,
        ?BsfVerified $partner = null,
        ?string $description = null,
    ): BloodDriveTimeline {
        $this->assertPartnerAllowed($action, $partner);

        return $drive->timeline()->create([
            'action' => $action,
            'recorded_by' => $actor?->getKey(),
            'description' => $description ?? $action->getLabel().'.',
            'partner_bsf_id' => $partner?->getKey(),
        ]);
    }

    /**
     * @throws LogicException
     */
    private function assertPartnerAllowed(BloodDriveAction $action, ?BsfVerified $partner): void
    {
        if ($partner === null || $action->carriesPartnerBsf()) {
            return;
        }

        throw new LogicException(sprintf(
            'R5.3-TAC9 sets partner_bsf_id only on BSF_INVITED and the three partner-response actions; [%s] may not carry one.',
            $action->value,
        ));
    }
}
