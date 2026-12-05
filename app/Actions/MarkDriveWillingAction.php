<?php

namespace App\Actions;

use App\Models\BloodDrive;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * R5.3-EX14: a donor marking themselves willing to attend a drive.
 *
 * Four independent conditions, all required, and each refused with its own
 * message because a donor who is told only "no" cannot tell which one to fix:
 *
 *  - the account is ACTIVE (R5.3-EX16 — a deactivated or suspended donor is not
 *    a voter at all, distinct from a vote that was deleted);
 *  - the drive is still upcoming (`NOW() < start`);
 *  - the drive is not currently cancelled (R5.3 blocks NEW votes while
 *    cancelled, and deletes none — this action never touches existing rows);
 *  - the donor is eligible by *that drive's* date.
 *
 * The eligibility check is a query through {@see Donor::scopeEligibleByDriveDate()},
 * not an in-PHP re-derivation, so this and the DRIVE_* notification audiences
 * cannot disagree about who a drive's audience is. That scope already carries
 * the ACTIVE-account condition, so it is not re-checked here — one rule, read
 * from one place.
 *
 * Takes the acting {@see User}, never a donor id. There is deliberately no
 * parameter through which one donor could vote on another's behalf, which is
 * what makes "unauthorized donor IDs" (the plan's acceptance list) structurally
 * impossible rather than merely tested for.
 *
 * Re-voting is a no-op. The (donor_acc_id, blood_drive_id) unique index makes a
 * duplicate row impossible; this makes it not an error either, since a donor who
 * taps twice is not doing anything wrong and should not be shown a failure.
 */
class MarkDriveWillingAction
{
    /**
     * @throws ValidationException when any of the four conditions fails
     */
    public function handle(BloodDrive $drive, User $actor): void
    {
        $account = $this->activeAccount($actor);
        $donor = $this->donor($actor);

        if (! $drive->isUpcoming()) {
            throw ValidationException::withMessages([
                'blood_drive_id' => 'This drive has already started, so willingness can no longer be marked.',
            ]);
        }

        if ($drive->isCancelled()) {
            throw ValidationException::withMessages([
                'blood_drive_id' => 'This drive has been cancelled, so willingness can no longer be marked.',
            ]);
        }

        $eligible = Donor::query()
            ->whereKey($donor->getKey())
            ->eligibleByDriveDate($drive->start)
            ->exists();

        if (! $eligible) {
            throw ValidationException::withMessages([
                'blood_drive_id' => 'You are not eligible to donate on this drive\'s date.',
            ]);
        }

        try {
            $drive->willingDonors()->firstOrCreate(
                ['donor_acc_id' => $account->getKey()],
                ['marked_at' => now()],
            );
        } catch (UniqueConstraintViolationException) {
            // Concurrent double-tap: the unique index already won. The desired
            // end state (a vote exists) holds; no error, no second row.
        }
    }

    /**
     * R5.3-EX16's precondition, stated as its own refusal.
     *
     * Read separately from the eligibility query purely for the message: a
     * donor whose account is deactivated needs to be told that is *why*, rather
     * than being told they are ineligible and left to guess.
     */
    private function activeAccount(User $actor): DonorAccount
    {
        $account = $actor->donorAccount;

        // DonorAccount::isActive() rather than comparing the raw column, so this
        // stays the one definition of "allowed to act" that the donor guard's
        // provider and every authorization check already share.
        if (! $account?->isActive()) {
            throw ValidationException::withMessages([
                'blood_drive_id' => 'Only an active donor account can mark willingness to attend.',
            ]);
        }

        return $account;
    }

    private function donor(User $actor): Donor
    {
        $donor = $actor->donor;

        if ($donor === null) {
            throw ValidationException::withMessages([
                'blood_drive_id' => 'No donor record is linked to this account.',
            ]);
        }

        return $donor;
    }
}
