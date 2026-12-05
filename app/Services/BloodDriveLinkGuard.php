<?php

namespace App\Services;

use App\Models\BloodDrive;
use App\Models\BsfVerified;
use Illuminate\Validation\ValidationException;

/**
 * R5.3 (drafted) - the one place a donation attempt may be tied to a drive.
 *
 * What may be linked is `BloodDrive::linkableBy()`: the facility took part (it hosted the
 * drive or holds an *accepted* partner row), the drive has started, and it was not
 * cancelled. That scope is the decision; this class only adds the reason when it says no.
 *
 * The attempt's own time is **not** checked against the drive's hours. Staff attest that
 * the attempt happened, and may be recording days later (`decisions.md` R5.3); the system
 * warns when it falls outside the window and records that it did, and does not refuse.
 *
 * One enforcement point because every link goes through `StartDonationAttemptAction`, and a
 * second definition could drift from the picker's.
 */
class BloodDriveLinkGuard
{
    /**
     * The drive row is locked, so a cancellation and a first link serialise on it instead
     * of both passing their own check.
     *
     * @throws ValidationException when the drive does not exist, the facility did not take
     *                             part, or the drive has not started or was cancelled
     */
    public function assertLinkable(int $bloodDriveId, BsfVerified $actingBsf): BloodDrive
    {
        $drive = BloodDrive::query()->whereKey($bloodDriveId)->lockForUpdate()->first();

        if ($drive === null) {
            throw ValidationException::withMessages([
                'from_blood_drive_id' => 'The selected blood drive does not exist.',
            ]);
        }

        $linkable = BloodDrive::query()->whereKey($bloodDriveId)->linkableBy($actingBsf)->exists();

        if (! $linkable) {
            throw ValidationException::withMessages([
                'from_blood_drive_id' => $this->reasonNotLinkable($drive, $actingBsf),
            ]);
        }

        // The first link bumps the drive's version in the same transaction, so an edit
        // holding the old version loses the race.
        if (! $drive->hasLinks()) {
            $drive->forceFill(['version' => $drive->version + 1])->save();
        }

        return $drive;
    }

    /** The no-op case, so callers with a nullable column do not branch themselves. */
    public function assertLinkableWhenPresent(?int $bloodDriveId, BsfVerified $actingBsf): ?BloodDrive
    {
        return $bloodDriveId === null ? null : $this->assertLinkable($bloodDriveId, $actingBsf);
    }

    private function reasonNotLinkable(BloodDrive $drive, BsfVerified $actingBsf): string
    {
        if (! $drive->isHostedBy($actingBsf) && ! $drive->hasAcceptedPartner($actingBsf)) {
            return 'Only the hosting facility or an accepted partner facility can link a record to this drive.';
        }

        if ($drive->isCancelled()) {
            return 'This blood drive was cancelled, so no donation can be linked to it.';
        }

        return 'This blood drive has not started yet, so no donation can be linked to it.';
    }
}
