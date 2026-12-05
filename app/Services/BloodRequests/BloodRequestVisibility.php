<?php

namespace App\Services\BloodRequests;

use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use Illuminate\Database\Eloquent\Builder;

/**
 * R5.1/R7.4: the one visibility rule for a blood request.
 *
 * A request starts private to the facility administering it. Publishing is the
 * one-way door that makes it visible network-wide, and there is no third state:
 * `published_at` is set once and never nulled, so a request that should stop
 * being actionable is cancelled rather than un-published.
 *
 * This rule already existed, inline, as the visibility half of
 * DonationTargetService::assertRequestTargetable() - a donor may only attempt
 * toward a request their own bank can see. It is extracted here rather than
 * restated so that the target-selection path and the R5.1 staff surface cannot
 * disagree about who may see what; the very next requirement to need it,
 * R7.4's facility tier, reads it here too.
 *
 * Patient identity is deliberately absent from this rule and from every
 * query shape built on it. R7.4 confines patient name fields to the
 * requesting facility, which is a narrower rule than visibility: a published
 * request is readable network-wide, but only its slots, type, and status are.
 *
 * The last two rules are slot-level rather than request-level, and are here for
 * the same reason: a published request being readable network-wide says nothing
 * about the two slot fields R7.4 explicitly holds back - the facility named on a
 * slot, and the unit behind it.
 */
class BloodRequestVisibility
{
    /**
     * R5.1: may this account act on requests at all. No role gate - recording
     * and publishing a request are ordinary operational acts, so a plain
     * STAFF-role account at an active facility is exactly as entitled as an
     * ADMINISTRATOR (contrast R3.3, where managing staff accounts is a
     * different matter).
     */
    public function actsOnRequests(BsfStaffAccount $staff): bool
    {
        $staff->loadMissing('bsfVerified');

        return $staff->isActive();
    }

    /**
     * The rule itself. Deliberately answers only "is this row readable", not
     * "may this staff member change it": ownership of the request (whether it
     * is theirs to publish or to edit) is a separate question, and mixing the
     * two would let a published request read as editable by any facility.
     */
    public function mayView(BloodRequest $request, BsfStaffAccount $staff): bool
    {
        if (! $this->actsOnRequests($staff)) {
            return false;
        }

        return $this->isOwnFacility($request, $staff)
            || $request->published_at !== null;
    }

    /**
     * R5.1: from_verified_bsf_id is the administering facility, and it is
     * app-enforced to equal requested_by's own facility - never independently
     * editable. So "my facility" is a plain comparison against that column, and
     * the same comparison the tenancy scope makes.
     */
    public function isOwnFacility(BloodRequest $request, BsfStaffAccount $staff): bool
    {
        return (int) $request->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    /**
     * The list-side form of mayView(). Written as a single grouped condition so
     * it stays one rule rather than two queries the caller has to union.
     */
    public function scopeVisibleTo(Builder $query, BsfStaffAccount $staff): Builder
    {
        if (! $this->actsOnRequests($staff)) {
            // Fails closed, matching R7.5's rule for the domain log: an
            // account that cannot act sees nothing, never everything.
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($staff): void {
            $query
                ->where('from_verified_bsf_id', $staff->bsf_verified_id)
                ->orWhereNotNull('published_at');
        });
    }

    /**
     * R7.4-TAC: `handling_bsf_verified_id` is visible to the requesting facility
     * and to the facility named in the field itself, and to nobody else - not an
     * uninvolved verified BSF, and never at the public/donor tier.
     *
     * Publishing a request does not widen this. R7.4 opens the request's own
     * fields and its per-slot status network-wide, and names this one field as
     * the exception, because it is the only slot field that names a third
     * facility.
     */
    public function mayViewHandlingFacility(BloodRequestUnit $slot, BsfStaffAccount $staff): bool
    {
        $slot->loadMissing(['request', 'handlingBsf']);

        if ($slot->handling_bsf_verified_id === null) {
            return false;
        }

        if ((int) $slot->request->from_verified_bsf_id === (int) $staff->bsf_verified_id) {
            return true;
        }

        return (int) $slot->handling_bsf_verified_id === (int) $staff->bsf_verified_id;
    }

    /**
     * R7.4-AC/TAC: `blood_units` field-level data - type, status, expiration, and
     * a standing label derived from them - is visible only to the unit's current
     * custodian, and R7.4 states there is no exception granting it to a
     * requesting facility.
     *
     * This is deliberately not mayView(): the slot table is readable network-wide
     * once published (R7.4's facility tier), so what it may show about a unit
     * the viewer does not hold is a separate, narrower question from whether they
     * may read the slot at all. The serial number survives as the identifier the
     * slot is referred by; the standing behind it does not.
     */
    public function mayViewUnitStanding(BloodRequestUnit $slot, BsfStaffAccount $staff): bool
    {
        $unit = $slot->assignedBloodUnit;

        return $unit !== null
            && (int) $unit->kept_by_verified_bsf === (int) $staff->bsf_verified_id;
    }
}
