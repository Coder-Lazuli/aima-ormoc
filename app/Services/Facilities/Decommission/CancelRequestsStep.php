<?php

namespace App\Services\Facilities\Decommission;

use App\Enums\BloodRequestStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Services\Facilities\DecommissionStep;
use Illuminate\Support\Facades\DB;

/**
 * R3.1: every open request of the facility is cancelled, slot by slot, as the requesting facility's cancellation. A unit
 * linked to a slot goes back to the facility that holds it (its reservation cleared). A slot already issued, in
 * transit or out of the system is past cancelling and is left; the unit step settles a unit still on its way.
 */
class CancelRequestsStep implements DecommissionStep
{
    public function __construct(
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
    ) {}

    public function key(): string
    {
        return 'requests';
    }

    public function settle(BsfVerified $facility, FacilityDecommission $run): array
    {
        $requests = 0;
        $slots = 0;

        $ids = BloodRequest::query()->withoutGlobalScopes()
            ->where('from_verified_bsf_id', $facility->getKey())
            ->whereIn('status', [BloodRequestStatus::Pending->value, BloodRequestStatus::UnitsAssigned->value, BloodRequestStatus::UnitsOnSite->value])
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$requests, &$slots): void {
                $request = BloodRequest::query()->withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();

                if ($request === null) {
                    return;
                }

                $cancellable = $request->units()->orderBy('id')->lockForUpdate()->get()
                    ->filter(fn (BloodRequestUnit $slot): bool => $slot->status->canBeCancelled());

                foreach ($cancellable as $slot) {
                    $unit = $slot->assignedBloodUnit()->lockForUpdate()->first();
                    $reason = 'The requesting facility was decommissioned.';

                    $unit === null
                        ? $this->matcher->revertSlot($slot, null, RequestUnitAction::RequesterCancelled, null, $reason)
                        : $this->matcher->unlinkSlot($slot, $unit, RequestUnitAction::RequesterCancelled, null, $reason);

                    $slots++;
                }

                $this->requests->recompute($request->refresh());
                $requests++;
            });
        }

        return ['requests_settled' => $requests, 'slots_cancelled' => $slots];
    }
}
