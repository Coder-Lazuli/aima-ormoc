<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Enums\RequestUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestVisibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.1: cancel a blood request, which is cancelling every slot of it that can still be cancelled.
 *
 * A request has no status of its own to set: it is cancelled when its last slot is (R5.1), so this is the slots'
 * cancellation done together, each as the requesting facility's cancellation, with whatever unit sits on one
 * returned to inventory as for a slot cancelled alone (`CancelRequestUnitAction`). A slot already issued, in transit or
 * out of the system is past cancelling and is left as it is; a request with only such slots has nothing to cancel.
 *
 * Only an administrator of the requesting facility may, since it ends the whole ask. A facility working one slot may
 * still cancel that slot, but not the request.
 */
class CancelBloodRequestAction
{
    public function __construct(
        private readonly CancelRequestUnitAction $cancelSlot,
        private readonly BloodRequestVisibility $visibility,
    ) {}

    /**
     * @return int how many slots were cancelled
     */
    public function handle(BloodRequest $request, BsfStaffAccount $actor): int
    {
        return DB::transaction(function () use ($request, $actor): int {
            $request = BloodRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertMayCancel($request, $actor);

            $slots = $request->units()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (BloodRequestUnit $slot): bool => $slot->status->canBeCancelled());

            if ($slots->isEmpty()) {
                throw ValidationException::withMessages([
                    'request' => 'This request has no slot left to cancel.',
                ]);
            }

            $slots->each(fn (BloodRequestUnit $slot) => $this->cancelSlot->handle($slot, RequestUnitAction::RequesterCancelled, $actor));

            return $slots->count();
        });
    }

    private function assertMayCancel(BloodRequest $request, BsfStaffAccount $actor): void
    {
        if (! $this->visibility->actsOnRequests($actor) || ! $this->visibility->isOwnFacility($request, $actor)) {
            throw new AuthorizationException('Only the facility administering this request can cancel it.');
        }

        if ($actor->role !== BsfStaffRole::Administrator->value) {
            throw new AuthorizationException('Only an administrator can cancel a request.');
        }

        if ($request->from_unverified_bsf_id !== null) {
            throw new AuthorizationException('A paper request is ended from the donation or the unit it was made for.');
        }
    }
}
