<?php

namespace App\Actions;

use App\Enums\BloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Services\BloodDriveTimelineRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.3-EX9, EX10: cancelling a drive, and taking the cancellation back.
 *
 * Cancellation is an overlay, not a fourth state (R5.3-EX5), so the two columns
 * `cancelled_at` and `cancelled_by` are set and cleared together and nothing
 * else about the drive changes.
 *
 * Both are closed once the drive has *started* (owner direction, drafted): from `start`
 * nothing about a drive changes, cancelling included. A drive that has started has
 * happened, and its records may link to it, so a cancelled drive is always one that never
 * began. Cancelling an already-cancelled drive is a no-op, not a second cancellation.
 */
class CancelBloodDriveAction
{
    public function __construct(
        private readonly BloodDriveTimelineRecorder $timeline,
        private readonly BloodDriveNotifier $notifier,
    ) {}

    /**
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the host facility
     * @throws ValidationException when the drive has already started
     */
    public function cancel(BloodDrive $drive, BsfStaffAccount $actor, ?int $baseVersion = null): BloodDrive
    {
        $this->authorize($drive, $actor);

        if ($drive->hasStarted()) {
            throw ValidationException::withMessages([
                'cancelled_at' => 'A blood drive that has started can no longer be cancelled.',
            ]);
        }

        return DB::transaction(function () use ($drive, $actor, $baseVersion): BloodDrive {
            $locked = $this->lockAndVersionCheck($drive, $baseVersion);

            if ($locked->isCancelled()) {
                return $locked;
            }

            // R5.3-TAC7: the two columns move together, so a drive is never
            // cancelled by nobody or cancelled-at-no-time.
            $locked->cancelled_at = now();
            $locked->cancelled_by = $actor->getKey();
            $locked->version = $locked->version + 1;
            $locked->save();

            // R5.3-EX9: cancelling clears no `willing` rows - the donors voted
            // to attend, and the drive is off. Reverting restores them.
            $this->timeline->record($locked, BloodDriveAction::Cancelled, $actor);

            // R5.3-AC3. No captured list is needed here, unlike a reschedule:
            // cancelling clears nothing, so the `willing` rows the audience needs
            // are still on the drive when this runs.
            $this->notifier->notifyCombined('DRIVE_CANCELLED', $locked);

            return $locked->refresh();
        });
    }

    /**
     * @throws AuthorizationException when the actor is not an ADMINISTRATOR at the host facility
     * @throws ValidationException when the drive has started or was never cancelled
     */
    public function revert(BloodDrive $drive, BsfStaffAccount $actor, ?int $baseVersion = null): BloodDrive
    {
        $this->authorize($drive, $actor);

        if ($drive->hasStarted()) {
            throw ValidationException::withMessages([
                'cancelled_at' => 'A blood drive that has started can no longer have its cancellation reverted.',
            ]);
        }

        if (! $drive->isCancelled()) {
            throw ValidationException::withMessages([
                'cancelled_at' => 'This blood drive is not cancelled.',
            ]);
        }

        return DB::transaction(function () use ($drive, $actor, $baseVersion): BloodDrive {
            $locked = $this->lockAndVersionCheck($drive, $baseVersion);

            $locked->cancelled_at = null;
            $locked->cancelled_by = null;
            $locked->version = $locked->version + 1;
            $locked->save();

            $this->timeline->record($locked, BloodDriveAction::CancellationReverted, $actor);

            // R5.3-AC3: the same combined audience as the cancellation itself.
            // Cancelling never cleared the `willing` rows, so reverting finds
            // every voter the cancellation reached still in place.
            $this->notifier->notifyCombined('DRIVE_CANCELLATION_REVERTED', $locked);

            return $locked->refresh();
        });
    }

    /**
     * @throws ValidationException
     */
    private function lockAndVersionCheck(BloodDrive $drive, ?int $baseVersion): BloodDrive
    {
        $locked = BloodDrive::query()->whereKey($drive->getKey())->lockForUpdate()->firstOrFail();

        if ($baseVersion !== null && (int) $baseVersion !== (int) $locked->version) {
            throw ValidationException::withMessages([
                'version' => 'This blood drive was modified by another user. Please refresh and try again.',
            ]);
        }

        return $locked;
    }

    /**
     * R5.3-EX2: cancelling and reverting are mutating actions, so they need an
     * ADMINISTRATOR at the host facility.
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
                'Only an administrator of the hosting facility can change a blood drive.'
            );
        }
    }
}
