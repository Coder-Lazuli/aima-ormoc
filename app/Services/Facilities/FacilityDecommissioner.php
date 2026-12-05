<?php

namespace App\Services\Facilities;

use App\Enums\FacilityDecommissionStatus;
use App\Models\FacilityDecommission;
use App\Services\AuditService;
use App\Services\Facilities\Decommission\CancelDrivesStep;
use App\Services\Facilities\Decommission\CancelOpenAttemptsStep;
use App\Services\Facilities\Decommission\CancelRequestsStep;
use App\Services\Facilities\Decommission\RetargetAttemptsStep;
use App\Services\Facilities\Decommission\SettleUnitsStep;
use LogicException;

/**
 * R3.1: carries out a decommission, step by step, in the order the requirement gives. Each step settles what is left
 * of its own part and says what it did; a run that stops is carried on from there, so a step must only ever take what
 * is still unsettled.
 *
 * The steps are added one at a time (B53): until they are, running one is refused rather than reported as completed,
 * so a run is never marked done with the facility's work untouched.
 */
class FacilityDecommissioner
{
    /** @return list<DecommissionStep> */
    public function steps(): array
    {
        return [
            app(CancelOpenAttemptsStep::class),
            app(RetargetAttemptsStep::class),
            app(CancelRequestsStep::class),
            app(SettleUnitsStep::class),
            app(CancelDrivesStep::class),
        ];
    }

    public function run(FacilityDecommission $run): void
    {
        $steps = $this->steps();

        if ($steps === []) {
            throw new LogicException('Decommissioning has no steps to run yet.');
        }

        $run->update(['status' => FacilityDecommissionStatus::Running, 'last_error' => null]);
        $facility = $run->bsfVerified()->firstOrFail();

        foreach ($steps as $step) {
            $run->update(['step' => $step->key()]);

            $done = $step->settle($facility, $run);

            $totals = $run->fresh()->totals ?? [];
            $totals[$step->key()] = $done;
            $run->update(['totals' => $totals]);
        }

        $run->update(['status' => FacilityDecommissionStatus::Completed, 'step' => null, 'finished_at' => now()]);

        // The system's own entry: no one pressed a button for the steps. The totals are what each step settled.
        app(AuditService::class)->record(
            code: 'FACILITY_DECOMMISSION_FINISHED',
            subjectType: 'blood_service_facilities',
            subjectId: $facility->bsf_id,
            description: "Finished decommissioning BSF {$facility->display_name}",
            details: ['totals' => $run->fresh()->totals],
            isSystem: true,
        );

        app(DecommissionNotices::class)->finished($run->fresh());
    }
}
