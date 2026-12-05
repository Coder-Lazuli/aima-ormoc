<?php

namespace App\Actions;

use App\Enums\BloodComponent;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Models\AppAdminAccount;
use App\Models\BsfScarcitySetting;
use App\Models\BsfVerified;
use App\Models\FacilityDecommission;
use App\Services\AuditService;
use App\Services\Facilities\FacilityInFlight;
use App\Services\Facilities\OpenAttemptCanceller;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.1: an app administrator changes a verified facility's kind. Active and suspended facilities may change; a
 * decommissioned one, or one being decommissioned, may not.
 *
 * A blood bank that becomes a blood station has its open donation attempts cancelled and their paper requests
 * released, and its donation hours cleared. A station that becomes a bank has every public alert turned on.
 * Everything happens in one transaction with the facility row locked, so a demotion is all or nothing: a station is
 * never left holding open attempts that nobody can act on. Drive partnerships are left as they are.
 */
class ChangeFacilityKindAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
        private readonly FacilityAudience $audience,
        private readonly FacilityInFlight $inFlight,
        private readonly OpenAttemptCanceller $canceller,
    ) {}

    /**
     * @return array{from: BsfKind, to: BsfKind, attempts: int, requests: int} what the change settled
     *
     * @throws AuthorizationException when the actor is not an active app administrator
     * @throws ValidationException when the name does not match, or the facility is decommissioned or being decommissioned
     */
    public function handle(BsfVerified $facility, AppAdminAccount $admin, string $typedName): array
    {
        if ($admin->suspended) {
            throw new AuthorizationException('Only an app administrator can change a facility\'s kind.');
        }

        return DB::transaction(function () use ($facility, $typedName): array {
            $locked = BsfVerified::query()->whereKey($facility->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === BsfStatus::Decommissioned) {
                throw ValidationException::withMessages(['facility' => 'This facility is decommissioned, so its kind cannot be changed.']);
            }

            if (FacilityDecommission::unfinishedFor($locked) !== null) {
                throw ValidationException::withMessages(['facility' => 'A decommission of this facility is under way, so its kind cannot be changed.']);
            }

            if (! $locked->confirmsName($typedName)) {
                throw ValidationException::withMessages(['facility_name' => 'Type the facility\'s name exactly to confirm.']);
            }

            $from = $locked->kind;
            $to = $from === BsfKind::BloodBank ? BsfKind::BloodStation : BsfKind::BloodBank;
            $lastingDeferrals = $this->inFlight->lastingDeferrals($locked);
            $settled = ['attempts' => 0, 'requests' => 0];

            if ($to === BsfKind::BloodStation) {
                $settled = $this->canceller->cancel(
                    $locked,
                    note: 'The blood bank became a blood station.',
                    reason: 'facility_kind_changed',
                    releaseNote: 'The donation that created this request ended: the blood bank became a blood station.',
                );
            } else {
                $this->turnEveryPublicAlertOn($locked);
            }

            // The saving hook clears a station's donation hours.
            $locked->update(['kind' => $to]);
            $locked->bsf->increment('version');
            $locked->increment('version');

            $this->audits->record(
                code: 'FACILITY_KIND_CHANGED',
                subjectType: 'blood_service_facilities',
                subjectId: $locked->bsf_id,
                description: "Changed BSF {$locked->display_name} from {$from->getLabel()} to {$to->getLabel()}",
                details: [
                    'from_kind' => $from->value,
                    'to_kind' => $to->value,
                    'from_status' => $locked->status->value,
                    'attempts_cancelled' => $settled['attempts'],
                    'paper_requests_released' => $settled['requests'],
                    'lasting_deferrals' => $lastingDeferrals,
                ],
            );

            $this->notifications->create(
                code: 'FACILITY_KIND_CHANGED',
                payload: [
                    'facility_id' => $locked->bsf_id,
                    'from_kind' => $from->value,
                    'to_kind' => $to->value,
                ],
                recipients: $this->audience->for($locked, administratorsOnly: true),
            );

            return ['from' => $from, 'to' => $to, ...$settled];
        });
    }

    private function turnEveryPublicAlertOn(BsfVerified $facility): void
    {
        $setting = BsfScarcitySetting::query()
            ->where('bsf_verified_id', $facility->getKey())
            ->lockForUpdate()
            ->first()
            ?? BsfScarcitySetting::create(['bsf_verified_id' => $facility->getKey(), 'updated_at' => now()]);

        $setting->update([
            ...collect(BloodComponent::cases())->mapWithKeys(fn (BloodComponent $component): array => [BsfScarcitySetting::alertsColumn($component) => true])->all(),
            'updated_at' => now(),
        ]);
    }
}
