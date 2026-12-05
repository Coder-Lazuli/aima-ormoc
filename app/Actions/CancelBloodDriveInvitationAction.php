<?php

namespace App\Actions;

use App\Enums\BloodDriveAction;
use App\Enums\BsfStaffRole;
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
 * R5.3 (drafted): the host takes back an invitation that has not been answered.
 *
 * Only a pending invitation. An accepted partnership is the partner's own to withdraw
 * (R5.3-EX11), and a host that wants out of it cancels the drive, so this never removes a
 * facility that agreed to take part.
 *
 * Like every partnership change it closes when the drive starts, and like a decline it deletes
 * the row (R5.3-AC7): the history is the timeline entry, `INVITATION_CANCELLED`, naming the
 * facility. That entry is the host's (R5.3-TAC10), so the invited facility sees the notice and
 * not the timeline row.
 *
 * The row is locked before it is judged, so a partner accepting at the same moment either wins
 * (the cancel is then refused as accepted) or loses (its accept finds no invitation).
 */
class CancelBloodDriveInvitationAction
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    /**
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the host facility
     * @throws ValidationException when the drive has started, or there is no unanswered invitation
     */
    public function handle(BloodDrive $drive, BsfVerified $partner, BsfStaffAccount $actor): void
    {
        $this->authorize($drive, $actor);

        if ($drive->hasStarted()) {
            throw ValidationException::withMessages([
                'partner_bsf_id' => 'This blood drive has started, so its partnerships can no longer change.',
            ]);
        }

        DB::transaction(function () use ($drive, $partner, $actor): void {
            /** @var BloodDriveBsfPartner|null $row */
            $row = $drive->partners()
                ->where('partner_bsf_id', $partner->getKey())
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw ValidationException::withMessages([
                    'partner_bsf_id' => 'This facility has no invitation to this blood drive.',
                ]);
            }

            if ($row->isAccepted()) {
                throw ValidationException::withMessages([
                    'partner_bsf_id' => 'This facility has already accepted. It can withdraw from the partnership itself.',
                ]);
            }

            $row->delete();

            $this->timeline->record($drive, BloodDriveAction::InvitationCancelled, $actor, $partner);

            $this->notifier->notifyInvitationCancelled($drive, $partner);
        });
    }

    /**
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
                'Only an administrator of the hosting facility can cancel an invitation to a blood drive.'
            );
        }
    }
}
