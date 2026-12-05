<?php

namespace App\Services\BloodDrives;

use App\Models\BloodDriveWillingDonor;
use App\Models\Donor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R5.3-EX15: re-validating a donor's willingness rows when their eligibility
 * changes underneath them.
 *
 * A vote is a promise to turn up on a date. When the donor's own record moves
 * underneath it — they donated, or staff deferred them — that promise can no
 * longer be kept, and the host's headcount would otherwise count someone who
 * cannot come.
 *
 * Three rules, and the differences between them are the whole point:
 *
 *  - **Scope** is every *not-yet-finished* drive the donor has voted on.
 *    Explicitly including cancelled ones, since a cancellation clears nothing
 *    (R5.3) and a revert can bring the drive back with the same vote needed.
 *  - **A DONATED trigger excepts its own drive.** R5.3-EX15 spells out why:
 *    clearing the vote for the drive somebody just donated at would erase a
 *    fulfilled one and make the host's live count drop at the exact moment the
 *    donation lands. A DEFERRED trigger has no such exception — a donor
 *    deferred at a drive genuinely is not donating there after all.
 *  - **INDEFINITE/PERMANENT removes outright**, same scope, same absence of an
 *    exception. There is no date by which such a donor could become eligible
 *    again, so recomputing per drive would answer the same way for all of them.
 *
 * Eligibility is re-derived per drive through
 * {@see Donor::scopeEligibleByDriveDate()} rather than approximated with the
 * donor's 90-day mark, because each drive has its own date and a donor can be
 * ineligible for next week's drive and eligible for the one after.
 *
 * Never notifies the donor. R5.3-EX15 says so explicitly, and the reasoning
 * holds: telling someone you removed a row they can no longer act on would be
 * announcing a correction to a promise they already know is stale.
 */
class DriveWillingSweeper
{
    /**
     * R5.3-EX15's DONATED trigger.
     *
     * @param  int|null  $fulfilledDriveId  the donation's own `from_blood_drive_id`,
     *                                      preserved when the sweep runs. Pass
     *                                      the attempt's column, not a resolved
     *                                      model, so "the drive this donation
     *                                      happened at" cannot drift.
     */
    public function afterDonation(Donor $donor, ?int $fulfilledDriveId = null): void
    {
        $this->sweep($donor, $fulfilledDriveId);
    }

    /**
     * R5.3-EX15's DEFERRED trigger.
     *
     * No severity parameter, deliberately: INDEFINITE and PERMANENT are handled
     * by the same recompute, because `scopeEligibleByDriveDate` admits only a
     * never-deferred or TEMPORARY donor, so those two fail for *every* date and
     * a separate "delete them all" branch would reach the identical answer. One
     * rule, with no branch that can drift from the scope's own definition.
     *
     * The caller passes the donor as it stands *after* the deferral was
     * written; eligibility is read from that row, not from the severity.
     */
    public function afterDeferral(Donor $donor): void
    {
        $this->sweep($donor, null);
    }

    /**
     * Delete the votes the donor can no longer keep.
     *
     * Reads the donor's not-yet-finished votes with their drives loaded, then
     * asks {@see Donor::scopeEligibleByDriveDate()} once per *distinct* start
     * date. Drives frequently share a date (a host running a weekend), and the
     * eligibility question is a function of the date alone, so this collapses
     * that case to a single query instead of one per row.
     */
    private function sweep(Donor $donor, ?int $exemptDriveId): void
    {
        $account = $donor->user?->donorAccount;

        // R5.3-EX16: a deactivated, suspended or blocked donor's vote is
        // "neither deleted nor cleared, just excluded from both while their
        // account isn't active" — and it counts again by itself the moment the
        // account returns to ACTIVE.
        //
        // So the whole sweep stands down here rather than filtering inside it.
        // Eligibility is read through scopeEligibleByDriveDate(), which itself
        // requires an ACTIVE account, so sweeping an inactive donor would answer
        // "ineligible" for every drive and delete exactly the rows EX16 says
        // must survive the account coming back.
        if ($account === null || ! $account->isActive()) {
            return;
        }

        $votes = BloodDriveWillingDonor::query()
            ->where('donor_acc_id', $account->getKey())
            ->whereHas('drive', fn (Builder $query): Builder => $query->where('end', '>', now()))
            ->with('drive')
            ->get();

        if ($votes->isEmpty()) {
            return;
        }

        $failing = $this->ineligibleVotes($donor, $votes, $exemptDriveId);

        if ($failing->isEmpty()) {
            return;
        }

        BloodDriveWillingDonor::query()
            ->whereIn('id', $failing->all())
            ->delete();
    }

    /**
     * The vote ids whose drive this donor can no longer make.
     *
     * @param  Collection<int, BloodDriveWillingDonor>  $votes
     * @return Collection<int, int>
     */
    private function ineligibleVotes(Donor $donor, Collection $votes, ?int $exemptDriveId): Collection
    {
        $failing = collect();

        foreach ($votes->groupBy(fn (BloodDriveWillingDonor $vote): string => (string) $vote->drive->start) as $group) {
            $start = $group->first()->drive->start;

            $eligible = Donor::query()
                ->whereKey($donor->getKey())
                ->eligibleByDriveDate($start)
                ->exists();

            if ($eligible) {
                continue;
            }

            foreach ($group as $vote) {
                // The DONATED exception, applied here rather than at the call
                // site so it cannot be forgotten by a future trigger.
                if ($exemptDriveId !== null && (int) $vote->drive->getKey() === $exemptDriveId) {
                    continue;
                }

                $failing->push($vote->getKey());
            }
        }

        return $failing;
    }
}
