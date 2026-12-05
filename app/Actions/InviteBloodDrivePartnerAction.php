<?php

namespace App\Actions;

use App\Enums\BloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\BloodDriveTimelineRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.3-EX2, EX13, AC7: inviting a partner facility onto a drive.
 *
 * A row here means "invited or accepted" - R5.3-AC7 makes decline and withdraw
 * *delete* the row and leave the history to `blood_drive_timeline`, so there is
 * no status column and returning as a partner needs a fresh invitation.
 *
 * What it checks, besides uniqueness:
 *
 *  - **Whether the drive has started.** Drafted R5.3 closes partnerships (inviting,
 *    accepting, declining, withdrawing) from the start of the drive, replacing
 *    R5.3-EX13's "open at any time, including after the drive has finished". A late
 *    partner can therefore no longer join the record of a drive that already began.
 *
 * What it deliberately does not check:
 *
 *  - **Whether the drive is cancelled.** R5.3-EX8 makes cancellation irrelevant
 *    to everything except new `willing` votes, and EX9 extends that to linking.
 *    An invitation is neither.
 *
 * The one rule enforced here is uniqueness: the schema's unique pair makes a
 * second invitation to the same facility an insert collision, which is caught
 * and reported as a validation error rather than surfacing as a driver error.
 */
class InviteBloodDrivePartnerAction
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    /**
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the host facility
     * @throws ValidationException when the facility is already invited, is the host, or is not verified
     */
    public function handle(
        BloodDrive $drive,
        BsfVerified $partner,
        BsfStaffAccount $actor,
    ): BloodDriveBsfPartner {
        $this->authorize($drive, $actor);

        if ($drive->hasStarted()) {
            throw ValidationException::withMessages([
                'partner_bsf_id' => 'This blood drive has started, so partners can no longer be invited.',
            ]);
        }

        // R3.1: nothing new is linked to a suspended facility.
        if ($partner->status !== BsfStatus::Active) {
            throw ValidationException::withMessages([
                'partner_bsf_id' => 'This facility is not available to be invited.',
            ]);
        }

        if ((int) $drive->headed_by_verified_bsf === (int) $partner->getKey()) {
            throw ValidationException::withMessages([
                'partner_bsf_id' => 'The hosting facility is already involved in this drive.',
            ]);
        }

        if ($drive->partners()->where('partner_bsf_id', $partner->getKey())->exists()) {
            throw ValidationException::withMessages([
                'partner_bsf_id' => 'This facility has already been invited to this drive.',
            ]);
        }

        return DB::transaction(function () use ($drive, $partner, $actor): BloodDriveBsfPartner {
            $row = BloodDriveBsfPartner::query()->create([
                'blood_drive_id' => $drive->getKey(),
                'partner_bsf_id' => $partner->getKey(),
                'invited_at' => now(),
                // Pending, not accepted. A pending row is deliberately not a
                // participation basis for linking (TAC4), which is what makes
                // `accepted_at` the whole of what "accepted" means.
                'accepted_at' => null,
            ]);

            // R5.3-TAC5 and TAC9: recorded with the drive, and naming the
            // partner it concerns. The host recorded it, so it stays out of the
            // partner's own visible rows (TAC10).
            $this->timeline->record($drive, BloodDriveAction::BsfInvited, $actor, $partner);

            // R5.3-AC4, inside the transaction: a rolled-back invitation takes the
            // notice with it, so nobody is told about an invitation that never
            // happened.
            $this->notifier->notifyInvitedFacility($drive, $partner);

            return $row;
        });
    }

    /**
     * R5.3-EX2: inviting is a mutating action on the host's drive, so it needs
     * an ADMINISTRATOR at the host facility.
     *
     * @throws AuthorizationException
     */
    private function authorize(BloodDrive $drive, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
            || (int) $drive->headed_by_verified_bsf !== (int) $actor->bsf_verified_id
        ) {
            throw new AuthorizationException(
                'Only an administrator of the hosting facility can invite a partner to a blood drive.'
            );
        }
    }
}
