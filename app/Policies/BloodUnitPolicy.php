<?php

namespace App\Policies;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\User;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitDonation;
use Filament\Facades\Filament;

/**
 * R4.2 facility side. The domain gate is BloodUnitCustody, and this policy
 * defers to it rather than restating the rule, so the two cannot drift.
 *
 * Read access is custody-scoped: a facility sees the units it currently holds.
 * That is the same axis R7.4's facility tier will scope the domain logs by,
 * via blood_unit_timeline.bsf_verified_id_at_time.
 *
 * Creating a unit (R4.2.9) has no custodian to compare against, so it is gated
 * only on the account being active staff at an active verified facility - no
 * role gate, and deliberately not a blood-bank-only gate, since a blood station
 * may add a unit exactly as a blood bank may.
 */
class BloodUnitPolicy
{
    public function __construct(
        private readonly BloodUnitCustody $custody,
    ) {}

    public function viewAny(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        if ($staff === null || ! $this->custody->mayAdd($staff)) {
            return false;
        }

        $tenant = Filament::getTenant();

        return $tenant === null || (int) $tenant->id === (int) $staff->bsf_verified_id;
    }

    public function create(User $user): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null && $this->custody->mayAdd($staff);
    }

    public function view(User $user, BloodUnit $unit): bool
    {
        $staff = $user->bsfStaffAccount;

        // A unit sent outside the network is shown to its sender as a unit that has left (the Transferred
        // tab's history page), never as a live page: whether it has since come back is not the sender's to see.
        return $staff !== null
            && $unit->status !== BloodUnitStatus::TransferredOutOfSystem
            && $this->custody->holds($unit, $staff);
    }

    public function update(User $user, BloodUnit $unit): bool
    {
        // R4.2.9's unit is born complete and fully screened; no blood-unit
        // field is ever staff-edited in place. Every later change to a unit is
        // an event recorded through BloodUnitLifecycleService.
        return false;
    }

    public function delete(User $user, BloodUnit $unit): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * R4.2.9's own ability, kept separate from update() so the create page can
     * authorize precisely this and nothing else.
     */
    public function addFromOutside(User $user): bool
    {
        return $this->create($user);
    }

    /**
     * R4.2.4. Named rather than folded into update() - which is a flat `false`
     * by design, since no blood_units column is ever staff-edited in place -
     * because the view page has to authorize a real intent, and because
     * "record the shared donation screening result" is a materially different
     * act from "change a field on this unit".
     *
     * Authority is custody alone. Whether the result is *legal* from the unit's
     * current status is the lifecycle table's question, and the page reads that
     * table for visibility rather than restating it here.
     */
    public function recordScreening(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.4, B76: revealing the screening markers of the donation this unit came from. Only an administrator of the
     * blood bank that recorded the donation, for an attempt they may open (DonationAttemptPolicy::revealScreening);
     * a facility that merely holds the unit never.
     */
    public function revealScreening(User $user, BloodUnit $unit): bool
    {
        $attempt = app(BloodUnitDonation::class)->attemptFor($unit, $user);

        return $attempt !== null && $user->can('revealScreening', $attempt);
    }

    /**
     * R4.2.5. Same axis as recordScreening - a plain STAFF account at the
     * holding facility, no role gate and no facility-kind gate, exactly as
     * BloodUnitCustody::holds() already settles for every R4.2 action. Every component is crossmatched.
     */
    public function recordCrossmatch(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.2. The same axis once more - a plain STAFF account at the holding
     * facility may record a processing yield. Named as its own ability for the
     * same reason recordScreening() is: it is a distinct act on the unit, not an
     * edit of one of its columns.
     */
    public function processComponents(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.3. The same axis once more - aliquoting is regular inventory handling,
     * so no role gate, and the domain's own `assertDerivable()` refuses an
     * ALIQUOT source and a TO_DISCARD unit regardless of who asks.
     */
    public function aliquot(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.5/R4.2.6. Issuing and handing one back are both acts by the
     * custodian, on the same axis as every other R4.2 event — the domain's own
     * gate decides whether the pairing behind the unit actually permits it.
     *
     * Named separately rather than folded into update() (which is a flat `false`
     * by design, since no blood_units column is ever staff-edited in place), for
     * the same reason recordScreening() is its own ability: each is a distinct
     * act on the unit rather than a change to one of its columns, and the unit
     * page authorizes each of them by name. Whether the act is *legal* from the
     * unit's current status stays the lifecycle table's question, which the page
     * reads separately for visibility.
     */
    public function issue(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.6, and its backdated correction of a lapsed window. The same custody
     * axis as issue(), and separate from it for the same reason: recording that
     * a bag came back is a different event from sending one out, and R4.2.6
     * keeps the second available indefinitely.
     */
    public function recordReturn(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R8.2. Either label, full or minimal, is printed by the facility that holds the unit: the minimal label skips
     * the screening and status gate, not the custody one. A facility that has handed a unit on prints neither.
     */
    public function printLabel(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /** R4.2.7, R5.2. The facility holding a unit takes it back from the request slot it is linked to. */
    public function releaseFromRequest(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.7, R4.2.10. Reserving starts from the unit's page and is an act by the facility that still holds the unit.
     * Handing batches over, returning them and receiving them are done on the batch pages, not by an ability of a unit.
     */
    public function reserve(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /**
     * R4.2.8. Confirming a bag was physically destroyed is an act by the facility holding the unit.
     * R4.2.8 puts no role restriction on it.
     */
    public function discard(User $user, BloodUnit $unit): bool
    {
        return $this->canActOn($user, $unit);
    }

    /** The custody gate shared by every act on a unit: active staff of the facility that holds it. */
    private function canActOn(User $user, BloodUnit $unit): bool
    {
        $staff = $user->bsfStaffAccount;

        return $staff !== null && $this->custody->holds($unit, $staff);
    }
}
