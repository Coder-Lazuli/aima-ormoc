<?php

namespace App\Services\BloodRequests;

use App\Actions\DeclineRequestUnitAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodUnitCustody;

/**
 * R5.2, R4.2.7: one "Release from request" on a request's slot, which is two decisions depending on who is looking.
 * The facility holding the linked unit takes it back (release); the requesting facility, when the unit comes from
 * another one, turns it away (decline). Both unlink the unit and reopen the slot, with a reason.
 *
 * A facility that is both (its own stock for its own request) releases, which also reaches a unit already on site.
 * A paper request's slot has neither: it is ended from its donation or its unit (R5.2).
 */
class SlotUnitRelease
{
    public const RELEASE = 'release';

    public const DECLINE = 'decline';

    public function __construct(
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestVisibility $visibility,
    ) {}

    /** Which decision this person takes on the slot's linked unit, or null when it is theirs to take neither. */
    public function path(BloodRequestUnit $slot, BsfStaffAccount $staff): ?string
    {
        $unit = $slot->assignedBloodUnit;
        $request = $slot->request;

        if ($unit === null || $request === null || $request->from_unverified_bsf_id !== null) {
            return null;
        }

        return match (true) {
            $this->custody->holds($unit, $staff) => self::RELEASE,
            $this->visibility->isOwnFacility($request, $staff) => self::DECLINE,
            default => null,
        };
    }

    /** Why the decision cannot be taken now, for the hover on the disabled item; null when it can. The actions refuse for the same reasons. */
    public function whyNot(BloodRequestUnit $slot, BsfStaffAccount $staff): ?string
    {
        return match ($this->path($slot, $staff)) {
            self::RELEASE => ReleaseLinkedUnitAction::whyNot($slot->assignedBloodUnit),
            self::DECLINE => DeclineRequestUnitAction::whyNot($slot, $staff),
            default => 'This unit cannot be released from this request.',
        };
    }
}
