<?php

namespace App\Services\BloodUnits;

use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * R4.2: the one authorization gate for acting on a blood unit.
 *
 * The unit's current custodian - not the facility that collected it, and not
 * the facility it is destined for - is what may act on it. R7.4 scopes unit
 * visibility the same way, so an actor who cannot see the unit cannot change
 * it either.
 *
 * This is deliberately a separate service rather than a per-action private
 * method: every R4.2 action needs it, and a single definition is the only way
 * the later Filament policy (R4.2 phase 9) can be guaranteed to agree with the
 * domain.
 *
 * Note: unlike R4.1's collection actions, this gate does not require
 * canPerformBankOnlyActions(). A blood station holds and crossmatches stock it
 * did not collect, so custody - not facility kind - is the axis here. That
 * helper's own docblock calls it the single enforcement point for the
 * bank-vs-station axis, which is true of R4.1 and not of R4.2; see
 * decisions.md, "Consolidated: facility kind".
 */
class BloodUnitCustody
{
    /**
     * @throws AuthorizationException
     */
    public function assertHeldBy(BloodUnit $unit, BsfStaffAccount $actor): void
    {
        if (! $this->holds($unit, $actor)) {
            throw new AuthorizationException(
                'Only active staff of the facility currently holding this blood unit can act on it.'
            );
        }
    }

    public function holds(BloodUnit $unit, BsfStaffAccount $actor): bool
    {
        return $this->actsOnBloodUnits($actor)
            && (int) $unit->kept_by_verified_bsf === (int) $actor->bsf_verified_id;
    }

    /**
     * R4.2.9: the facility-independent half of the gate - may this account act
     * on blood units at all. Creating a unit is not "acting on" an existing
     * one, so there is no custodian to compare against; the only question is
     * whether the account is active staff at an active verified facility.
     *
     * Deliberately NOT role- or kind-restricted: R4.2.9 opens inventory intake
     * to any STAFF-role account at any verified facility, so a blood station
     * may add a unit exactly as a blood bank may.
     *
     * @throws AuthorizationException
     */
    public function assertMayAdd(BsfStaffAccount $actor): void
    {
        if (! $this->actsOnBloodUnits($actor)) {
            throw new AuthorizationException(
                'Only active staff of an active verified facility can add a blood unit.'
            );
        }
    }

    public function mayAdd(BsfStaffAccount $actor): bool
    {
        return $this->actsOnBloodUnits($actor);
    }

    /**
     * The one definition of "an account allowed to touch blood units", shared
     * by every gate below so the Filament policy can be guaranteed to agree
     * with the domain. R5.1's request gates ask the identical question, so the
     * definition lives on the account itself rather than in either service.
     */
    private function actsOnBloodUnits(BsfStaffAccount $actor): bool
    {
        $actor->loadMissing('bsfVerified');

        return $actor->isActive();
    }

    /**
     * R4.2.7: the receiving side of a transfer. Deliberately NOT `holds()` -
     * custody stays with the sender throughout transit and only moves on the
     * receiver's confirmation, so at confirmation time the receiving facility is
     * precisely NOT yet the custodian.
     *
     * For a unit that left the system, the receiving verified BSF is whichever
     * one it physically re-entered through, which need not be the original
     * unverified destination - so the facility is passed in rather than derived
     * from the reservation.
     *
     * @throws AuthorizationException
     */
    public function assertReceivingAt(BsfStaffAccount $actor, BsfVerified $receivingBsf): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            ! $this->actsOnBloodUnits($actor)
            || (int) $actor->bsf_verified_id !== (int) $receivingBsf->getKey()
        ) {
            throw new AuthorizationException(
                'Only active staff of the receiving facility can confirm a transferred blood unit.'
            );
        }
    }
}
