<?php

namespace App\Actions;

use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordRequestUnitProgressAction
{
    /**
     * @param  Carbon|null  $occuredAt  R7.5-05: the real-world time of the event
     *                                  this row is derived from, when that event
     *                                  can be backdated. Null for a live staff
     *                                  decision, which happened just now.
     */
    public function handle(
        BloodRequestUnit $requestUnit,
        RequestUnitAction $action,
        BsfStaffAccount $actor,
        ?BsfVerified $handlingBsf = null,
        ?RequestUnitStatus $statusOverride = null,
        ?Carbon $occuredAt = null,
    ): BloodRequestUnit {
        return DB::transaction(function () use ($requestUnit, $action, $actor, $handlingBsf, $statusOverride, $occuredAt): BloodRequestUnit {
            $requestUnit = BloodRequestUnit::query()
                ->whereKey($requestUnit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTransitionAllowed($requestUnit->status, $action);

            $requestUnit->update([
                'status' => $statusOverride ?? RequestUnitStatus::forAction($action),
                ...($handlingBsf === null ? [] : ['handling_bsf_verified_id' => $handlingBsf->getKey()]),
                'updated_at' => now(),
                'version' => $requestUnit->version + 1,
            ]);

            $requestUnit->timeline()->create([
                'action' => $action,
                'recorded_by' => $actor->getKey(),
                'description' => $action->getLabel().'.',
                'occured_at' => $occuredAt ?? now(),
            ]);

            return $requestUnit->refresh();
        });
    }

    private function assertTransitionAllowed(RequestUnitStatus $currentStatus, RequestUnitAction $action): void
    {
        // R5.2: SCREENING_UNIT only ever follows an open PENDING slot, and
        // only a PENDING slot is ever returned to by UNIT_REJECTED.
        $allowed = match ($action) {
            RequestUnitAction::ScreeningUnit => $currentStatus->isOpenForMatch(),
            RequestUnitAction::UnitRejected => ! $currentStatus->isOpenForMatch(),
            default => true,
        };

        if (! $allowed) {
            throw ValidationException::withMessages([
                'request_unit_id' => 'The request-unit status cannot accept this progress event.',
            ]);
        }
    }
}
