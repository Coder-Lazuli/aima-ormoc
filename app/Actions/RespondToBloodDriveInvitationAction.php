<?php

namespace App\Actions;

use App\Enums\BloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BsfStaffAccount;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\BloodDriveTimelineRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.3-EX3, EX13, AC7: the partner facility's own answers.
 *
 * All three are the *partner's* administrator deciding about the *partner's*
 * participation, never the host's - which is why none of them derives the acting
 * facility from the drive. A host admin has no standing to accept on a
 * facility's behalf; only that facility can.
 *
 * Which of the three applies is decided by the row's own state (R5.3-EX11):
 * accept answers a pending invitation, decline answers a pending one, and
 * withdraw answers an accepted one. Getting them confused is the failure the
 * requirement's wording rules out, so each action refuses the other two's state
 * rather than quietly repairing it.
 *
 * Decline and withdraw **delete** the `blood_drive_bsf_partners` row (R5.3-AC7)
 * and leave the history to `blood_drive_timeline`, so a lapsed partner returns
 * only through a fresh invitation. Accept keeps the row and stamps it.
 *
 * Like the invitation, all three are closed once the drive has started (drafted R5.3,
 * replacing R5.3-EX13's "open indefinitely"). A partner who cannot attend must
 * withdraw before the drive begins; a pending invitation simply stays pending.
 */
class RespondToBloodDriveInvitationAction
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    /**
     * R5.3-EX3 / AC4: the partner accepts. The row survives with `accepted_at`
     * stamped, and from this moment the facility is a participation basis for
     * linking a donation or unit (TAC4).
     *
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the invited facility
     * @throws ValidationException when the invitation is missing, already accepted, or answered elsewhere
     */
    public function accept(BloodDrive $drive, BsfStaffAccount $actor): BloodDriveBsfPartner
    {
        $this->authorize($drive, $actor);
        $this->assertNotStarted($drive);

        $row = $this->pendingInvitation($drive, $actor);

        return DB::transaction(function () use ($drive, $row, $actor): BloodDriveBsfPartner {
            $row->accepted_at = now();
            $row->save();

            $this->timeline->record(
                $drive,
                BloodDriveAction::InvitedBsfAccepted,
                $actor,
                $actor->bsfVerified,
            );

            // R5.3-AC5: the *host's* administrators, not the partner's - the
            // partner already knows, it just said so.
            $this->notifier->notifyHostOfPartnerOutcome(
                $drive,
                'DRIVE_PARTNER_ACCEPTED',
                $actor->bsfVerified,
            );

            return $row;
        });
    }

    /**
     * R5.3-EX11 / AC7: the partner declines a pending invitation. The row is
     * deleted; the timeline keeps the fact that it was ever offered and refused.
     *
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the invited facility
     * @throws ValidationException when there is no pending invitation
     */
    public function decline(BloodDrive $drive, BsfStaffAccount $actor): void
    {
        $this->authorize($drive, $actor);
        $this->assertNotStarted($drive);

        $row = $this->pendingInvitation($drive, $actor);

        DB::transaction(function () use ($drive, $row, $actor): void {
            $this->timeline->record(
                $drive,
                BloodDriveAction::InvitedBsfDeclined,
                $actor,
                $actor->bsfVerified,
            );

            // Before the delete: the row is the only record that this facility
            // was ever on the drive, and the notice names the facility from it.
            $this->notifier->notifyHostOfPartnerOutcome(
                $drive,
                'DRIVE_PARTNER_DECLINED',
                $actor->bsfVerified,
            );

            $row->delete();
        });
    }

    /**
     * R5.3-EX11 / AC7: the partner withdraws from a partnership it had already
     * accepted. Same deletion as a decline, recorded distinctly because the two
     * are different facts - one refused, the other changed its mind.
     *
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the partner facility
     * @throws ValidationException when the partnership is not accepted
     */
    public function withdraw(BloodDrive $drive, BsfStaffAccount $actor): void
    {
        $this->authorize($drive, $actor);
        $this->assertNotStarted($drive);

        $row = $this->acceptedPartnership($drive, $actor);

        DB::transaction(function () use ($drive, $row, $actor): void {
            $this->timeline->record(
                $drive,
                BloodDriveAction::InvitedBsfWithdrawn,
                $actor,
                $actor->bsfVerified,
            );

            $this->notifier->notifyHostOfPartnerOutcome(
                $drive,
                'DRIVE_PARTNER_WITHDRAWN',
                $actor->bsfVerified,
            );

            $row->delete();
        });
    }

    /**
     * Drafted R5.3: partnerships close when the drive starts.
     *
     * @throws ValidationException
     */
    private function assertNotStarted(BloodDrive $drive): void
    {
        if ($drive->hasStarted()) {
            throw ValidationException::withMessages([
                'partnership' => 'This blood drive has started, so its partnerships can no longer change.',
            ]);
        }
    }

    /**
     * The pending-invitation half of EX11, shared by accept and decline.
     *
     * @throws ValidationException
     */
    private function pendingInvitation(BloodDrive $drive, BsfStaffAccount $actor): BloodDriveBsfPartner
    {
        $row = $this->partnership($drive, $actor);

        if (! $row->isAccepted()) {
            return $row;
        }

        throw ValidationException::withMessages([
            'partnership' => 'This invitation has already been accepted. Withdraw from the partnership instead of accepting it again.',
        ]);
    }

    /**
     * The accepted half of EX11, which only withdrawal answers.
     *
     * @throws ValidationException
     */
    private function acceptedPartnership(BloodDrive $drive, BsfStaffAccount $actor): BloodDriveBsfPartner
    {
        $row = $this->partnership($drive, $actor);

        if ($row->isAccepted()) {
            return $row;
        }

        throw ValidationException::withMessages([
            'partnership' => 'This invitation has not been accepted yet, so there is no partnership to withdraw from.',
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function partnership(BloodDrive $drive, BsfStaffAccount $actor): BloodDriveBsfPartner
    {
        $row = $drive->partners()
            ->where('partner_bsf_id', $actor->bsf_verified_id)
            ->first();

        if ($row !== null) {
            return $row;
        }

        throw ValidationException::withMessages([
            'partnership' => 'This facility has no invitation to this blood drive.',
        ]);
    }

    /**
     * R5.3-EX3: these three are the *partner's* administrator's decision, so the
     * gate is on the acting facility rather than the drive. A host admin has no
     * standing here, and a plain staff member has none either.
     *
     * The host is refused explicitly rather than left to fail on "no invitation
     * to this drive": the host administrator is an administrator like any other,
     * so without this check they would pass a role test and then be refused for
     * the wrong reason - which reads as a missing invitation rather than as
     * "you do not get to answer for someone else".
     *
     * @throws AuthorizationException
     */
    private function authorize(BloodDrive $drive, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
        ) {
            throw new AuthorizationException(
                'Only an administrator of the invited facility can answer a blood drive invitation.'
            );
        }

        if ((int) $drive->headed_by_verified_bsf === (int) $actor->bsf_verified_id) {
            throw new AuthorizationException(
                'The hosting facility cannot answer its own invitation; the invited facility decides.'
            );
        }
    }
}
