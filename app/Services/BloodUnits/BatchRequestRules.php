<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodRequests\RequestShape;
use Illuminate\Support\Collection;

/**
 * R4.2.10, R5.2: who and what may be linked to a blood request by scanning units onto it. One definition, used by the scan's
 * quick check and again by the submit, as BatchUnitRules is for a facility's stock.
 *
 * A unit is linked to the first open slot of its component, oldest first, so scanning more units of a component than the
 * request has open slots for is refused. A unit must be stored (a unit still in screening is linked by the collection that
 * makes it, not by a scan), exactly the request's blood type and Rh, and not have failed crossmatching against this request.
 */
class BatchRequestRules
{
    public function __construct(
        private readonly BatchUnitRules $units,
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodUnitCrossmatch $crossmatch,
    ) {}

    /** Why a staff member cannot link units to this request now, or null when they can. */
    public function requestRefusal(BloodRequest $request, BsfStaffAccount $actor): ?string
    {
        if (! $this->visibility->mayView($request, $actor)) {
            return 'This blood request is not one your facility can act on.';
        }

        // R5.2: a paper request is filled only by the donation or earmark that made it.
        if ($request->from_unverified_bsf_id !== null) {
            return 'A request for an unverified facility\'s patient can only be filled by the donation or earmark that created it.';
        }

        if ($request->status !== BloodRequestStatus::Pending) {
            return 'This blood request is no longer open.';
        }

        // R3.1: nothing new is linked to a suspended facility's request.
        if (! $request->requesterIsActive()) {
            return 'The facility that asked for this blood is suspended, so no unit can be linked to its request now.';
        }

        if ($this->openSlots($request)->isEmpty()) {
            return 'This request has no open slot for a unit.';
        }

        return null;
    }

    /**
     * The request's open slots, oldest first, as slots of a component.
     *
     * @return Collection<int, BloodRequestUnit>
     */
    public function openSlots(BloodRequest $request): Collection
    {
        return $request->units()
            ->where('status', RequestUnitStatus::Pending->value)
            ->orderBy('id')
            ->get();
    }

    /**
     * Why the unit cannot be linked to the request, or null when it can. `$alreadyTaken` is how many units of each component
     * the scan has already given a slot, so the open slots are not promised twice.
     *
     * @param  array<string, int>  $alreadyTaken  component => units
     */
    public function unitRefusal(BloodUnit $unit, BloodRequest $request, array $alreadyTaken = [], ?BloodBatch $into = null): ?string
    {
        return $this->unitRefusalFor($unit, RequestShape::fromRequest($request), $alreadyTaken, $into);
    }

    /**
     * The same, for a request that is not made yet: what a form has chosen so far (RequestShape).
     *
     * @param  array<string, int>  $alreadyTaken  component => units
     */
    public function unitRefusalFor(BloodUnit $unit, RequestShape $shape, array $alreadyTaken = [], ?BloodBatch $into = null): ?string
    {
        if (($reason = $this->units->unitRefusal($unit, $into)) !== null) {
            return $reason;
        }

        if ($unit->status !== BloodUnitStatus::Stored) {
            return 'Still in screening: it can be linked to a request once it is stored.';
        }

        if ((string) $unit->type !== $shape->type || (string) $unit->rh_factor !== $shape->rhFactor) {
            return 'Not the request\'s blood type.';
        }

        $component = (string) $unit->component;
        $open = (int) ($shape->open[$component] ?? 0);

        if ($open - (int) ($alreadyTaken[$component] ?? 0) <= 0) {
            return 'The request has no open slot for this component.';
        }

        if ($this->crossmatch->hasFailedFor($unit, $shape->patientId, $shape->requestId)) {
            return 'Failed crossmatching with this request\'s patient, so it cannot be linked to any of their requests.';
        }

        return null;
    }
}
