<?php

namespace App\Actions;

use App\Models\BloodDrive;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * R5.3-EX14's other direction: a donor taking their willingness back.
 *
 * Allowed while the drive is *upcoming*, and specifically allowed while it is
 * cancelled — a cancellation clears nothing (R5.3), so a donor left holding a
 * vote for a drive that may or may not happen needs to be able to say they are
 * not coming regardless of the drive's state.
 *
 * Refused once the drive is ongoing, which is also where the cast rule stops
 * being symmetric: after the start, staff are recording attendance and the vote
 * has stopped being the donor's to change. A finished drive is refused for the
 * same reason.
 *
 * Scoped to the acting donor's own row by construction — the delete is keyed on
 * the account resolved from the acting user, so one donor withdrawing cannot
 * touch another's vote even by passing a different drive's id.
 *
 * A donor with no vote is a no-op rather than an error: the desired end state
 * already holds.
 */
class WithdrawDriveWillingAction
{
    /**
     * @throws ValidationException once the drive has started
     */
    public function handle(BloodDrive $drive, User $actor): void
    {
        if (! $drive->isUpcoming()) {
            throw ValidationException::withMessages([
                'blood_drive_id' => 'This drive has already started, so willingness can no longer be withdrawn.',
            ]);
        }

        $account = $actor->donorAccount;

        // R5.3-EX16: an inactive donor's vote is neither deleted nor cleared;
        // it counts again once the account returns to ACTIVE. Withdrawing while
        // the account is inactive would erase that promise, so stand down.
        if ($account === null || ! $account->isActive()) {
            return;
        }

        $drive->willingDonors()
            ->where('donor_acc_id', $account->getKey())
            ->delete();
    }
}
