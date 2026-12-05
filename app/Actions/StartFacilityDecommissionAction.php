<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Enums\FacilityDecommissionStatus;
use App\Jobs\DecommissionFacilityJob;
use App\Models\AppAdminAccount;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\AuditService;
use App\Services\Facilities\FacilityInFlight;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.1: starts decommissioning a verified facility. In one short transaction, with the facility row locked, it checks the
 * admin typed the facility's name, flips the status (so the facility is offered nowhere from this moment), records the
 * run and queues the work. The rest happens in the background (DecommissionFacilityJob).
 *
 * A facility that is already decommissioned, or has a run that is not finished, is refused, so a double click or a
 * second admin cannot start a second run.
 */
class StartFacilityDecommissionAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
        private readonly FacilityAudience $audience,
        private readonly FacilityInFlight $inFlight,
    ) {}

    /**
     * @throws AuthorizationException when the actor is not an active app administrator
     * @throws ValidationException when the name does not match, or the facility is already decommissioned or being decommissioned
     */
    public function handle(BsfVerified $facility, AppAdminAccount $admin, string $typedName): FacilityDecommission
    {
        if ($admin->suspended) {
            throw new AuthorizationException('Only an app administrator can decommission a facility.');
        }

        $run = DB::transaction(function () use ($facility, $admin, $typedName): FacilityDecommission {
            $locked = BsfVerified::query()->whereKey($facility->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === BsfStatus::Decommissioned) {
                throw ValidationException::withMessages(['facility' => 'This facility is already decommissioned.']);
            }

            if (FacilityDecommission::unfinishedFor($locked) !== null) {
                throw ValidationException::withMessages(['facility' => 'A decommission of this facility is already under way.']);
            }

            if (! $locked->confirmsName($typedName)) {
                throw ValidationException::withMessages(['facility_name' => 'Type the facility\'s name exactly to confirm.']);
            }

            $inFlight = $this->inFlight->counts($locked);
            $fromStatus = $locked->status;

            $locked->update(['status' => BsfStatus::Decommissioned]);
            $locked->bsf->increment('version');
            $locked->increment('version');

            $run = FacilityDecommission::query()->create([
                'bsf_verified_id' => $locked->getKey(),
                'started_by' => $admin->getKey(),
                'status' => FacilityDecommissionStatus::Running,
                'totals' => ['in_flight_when_started' => $inFlight],
            ]);

            $this->audits->record(
                code: 'FACILITY_DECOMMISSIONED',
                subjectType: 'blood_service_facilities',
                subjectId: $locked->bsf_id,
                description: "Decommissioned BSF {$locked->display_name}",
                details: ['from_status' => $fromStatus->value, 'in_flight' => $inFlight],
            );

            $this->notifications->create(
                code: 'FACILITY_DECOMMISSIONED',
                payload: [
                    'facility_id' => $locked->bsf_id,
                    'from_status' => $fromStatus->value,
                    'to_status' => BsfStatus::Decommissioned->value,
                ],
                recipients: $this->audience->for($locked, administratorsOnly: true),
            );

            return $run;
        });

        DecommissionFacilityJob::dispatch($run->getKey())->afterCommit();

        return $run;
    }
}
