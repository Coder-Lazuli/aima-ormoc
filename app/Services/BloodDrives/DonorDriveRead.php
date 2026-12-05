<?php

namespace App\Services\BloodDrives;

use App\Enums\BsfStatus;
use App\Models\BloodDrive;
use App\Models\Donor;
use App\Models\User;
use App\Support\BloodDriveShare;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * R5.3's donor-facing read model for blood drives.
 *
 * Two decisions worth stating, because both are privacy requirements rather
 * than presentation choices:
 *
 *  - **No donor identities.** R5.3-EX17 makes a `willing` row visible only to
 *    the donor who cast it, and gives host staff an aggregate count. This
 *    resolves a drive's votes to exactly one thing: whether *this* donor has
 *    voted. There is no code path here that can return another donor's row, let
 *    alone a list of them.
 *
 *  - **No timeline.** A drive's `blood_drive_timeline` records partner
 *    accept/decline/withdraw outcomes against named facilities (R5.3-TAC7). That
 *    is a facility-tier concern; a donor sees the drive's schedule, venue,
 *    cancellation state, host and accepted partners, and nothing about how the
 *    hosting arrangements got there.
 *
 * Eligibility is computed per drive against that drive's own date, via
 * {@see Donor::scopeEligibleByDriveDate()} — the same scope the DRIVE_*
 * notification audiences use, so the button on this page and the audience that
 * was told about the drive cannot disagree about who it is for.
 *
 * @phpstan-type DriveView array{
 *     id: int,
 *     venue_name: string,
 *     complete_address: string,
 *     maps_query: string,
 *     starts_at: string,
 *     ends_at: string,
 *     posted_at: string,
 *     starts_at_iso: string,
 *     ends_at_iso: string,
 *     posted_at_iso: string,
 *     host_name: string,
 *     host_logo_url: ?string,
 *     host_initials: string,
 *     banner_url: ?string,
 *     partners: list<string>,
 *     organization_partners: list<string>,
 *     share: array{publicUrl: string, facebookUrl: string}|null,
 *     cancelled: bool,
 *     phase: string,
 *     willing: bool,
 *     can_vote: bool,
 *     vote_blocked_reason: ?string
 * }
 */
class DonorDriveRead
{
    /**
     * Drives a donor can see: uncancelled, not yet finished, soonest first.
     *
     * Finished drives drop off — a drive that has happened is not something a
     * donor can act on — and cancelled drives never list: there is nothing to
     * attend. Staff keep seeing cancelled drives through the resource.
     *
     * @return LengthAwarePaginator<int, DriveView>
     */
    public function forDonor(User $user, int $perPage = 10, ?int $page = null): LengthAwarePaginator
    {
        $drives = BloodDrive::query()
            ->notYetFinished()
            ->notCancelled()
            ->with(['headedBy', 'partners.partnerBsf'])
            ->orderBy('start')
            ->orderBy('id')
            ->paginate($perPage, page: $page);

        if ($drives->isEmpty()) {
            return $drives;
        }

        $drives->setCollection($this->views($user, $drives->getCollection()));

        return $drives;
    }

    /**
     * One drive the donor can see (not cancelled, not finished), or null. The donor API's detail.
     *
     * @return DriveView|null
     */
    public function find(User $user, int $id): ?array
    {
        $drive = BloodDrive::query()
            ->notYetFinished()
            ->notCancelled()
            ->with(['headedBy', 'partners.partnerBsf'])
            ->find($id);

        return $drive === null ? null : $this->viewFor($user, $drive);
    }

    /**
     * One drive as it stands for this donor, whatever its state. After a vote the answer carries the drive's new
     * `willing`, `can_vote` and reason, including a drive that was cancelled or has started since.
     *
     * @return DriveView
     */
    public function viewFor(User $user, BloodDrive $drive): array
    {
        $drive->loadMissing(['headedBy', 'partners.partnerBsf']);

        return $this->views($user, collect([$drive]))->first();
    }

    /**
     * The drives projected for this donor: their own votes and their eligibility by each drive's date.
     *
     * @param  Collection<int, BloodDrive>  $drives
     * @return Collection<int, DriveView>
     */
    private function views(User $user, Collection $drives): Collection
    {
        $donor = $user->donor;
        $account = $user->donorAccount;
        $canVoteAtAll = $account?->isActive() ?? false;

        // The acting donor's own votes, fetched for exactly these drives. One
        // query either way, and the ids are concrete rather than a correlated
        // subquery per row.
        $ownVotes = $account === null
            ? collect()
            : $account->willingDonors()
                ->whereIn('blood_drive_id', $drives->map(fn (BloodDrive $drive) => $drive->getKey())->all())
                ->pluck('blood_drive_id')
                ->flip();

        // Eligibility is a function of the drive's date alone, so a host running
        // several drives on one date is one query rather than one per row. The
        // same grouping DriveWillingSweeper uses, for the same reason.
        $eligibleByDate = $this->eligibleDates($donor, $drives);

        return $drives->map(
            fn (BloodDrive $drive): array => $this->view($drive, $ownVotes, $canVoteAtAll, $eligibleByDate)
        )->values();
    }

    /**
     * Which of these drives' start dates the donor is eligible by.
     *
     * @param  Collection<int, BloodDrive>  $drives
     * @return array<string, bool>
     */
    private function eligibleDates(?Donor $donor, $drives): array
    {
        if ($donor === null) {
            return [];
        }

        $dates = $drives->pluck('start')->unique(fn ($start): string => (string) $start);

        return $dates
            ->mapWithKeys(fn ($start): array => [
                (string) $start => Donor::query()
                    ->whereKey($donor->getKey())
                    ->eligibleByDriveDate($start)
                    ->exists(),
            ])
            ->all();
    }

    /**
     * One drive, projected to the fields R5.3 gives a donor.
     *
     * @param  Collection<int, int>  $ownVotes  keyed by drive id
     * @param  array<string, bool>  $eligibleByDate  keyed by the drive's `start`
     * @return DriveView
     */
    private function view(BloodDrive $drive, $ownVotes, bool $canVoteAtAll, array $eligibleByDate): array
    {
        $willing = $ownVotes->has($drive->getKey());

        [$canVote, $reason] = $this->voteAvailability(
            $drive,
            $willing,
            $canVoteAtAll,
            $eligibleByDate[(string) $drive->start] ?? false,
        );

        return [
            'id' => (int) $drive->getKey(),
            'venue_name' => $drive->venue_name,
            'complete_address' => $drive->complete_address,
            // R3.6's external map link. A donor is given a place to navigate to,
            // never an embedded map.
            'maps_query' => $this->mapsQuery($drive),
            'starts_at' => $drive->start->format('M j, Y g:i A'),
            'ends_at' => $drive->end->format('M j, Y g:i A'),
            'posted_at' => $drive->created_at->format('M j, Y g:i A'),
            // The same moments for a client that formats them itself (the donor API), never for the panel.
            'starts_at_iso' => $drive->start->toIso8601String(),
            'ends_at_iso' => $drive->end->toIso8601String(),
            'posted_at_iso' => $drive->created_at->toIso8601String(),
            'host_name' => (string) ($drive->headedBy?->display_name ?? 'A partner facility'),
            'host_logo_url' => $drive->headedBy?->logoUrl,
            'host_initials' => $drive->headedBy?->initials() ?? '',
            'banner_url' => $drive->banner_url,
            'partners' => $drive->partners
                ->whereNotNull('accepted_at')
                ->map(fn ($row): ?string => $row->partnerBsf?->display_name)
                ->filter()
                ->values()
                ->all(),
            // R5.3: organization partners are names only, no account and no
            // accept/decline state, so this list is the whole of them.
            'organization_partners' => array_values((array) ($drive->organization_partners ?? [])),
            'share' => $drive->headedBy?->status === BsfStatus::Active ? BloodDriveShare::links($drive->id) : null,
            'cancelled' => $drive->isCancelled(),
            'phase' => $this->phase($drive),
            'willing' => $willing,
            'can_vote' => $canVote,
            'vote_blocked_reason' => $reason,
        ];
    }

    /**
     * Whether the drive should offer a vote button, and if not, why.
     *
     * Ordered as R5.3 states them: account, then the drive's own state, then
     * eligibility. The order matters only for the message — any single failure
     * refuses — but a donor who is both ineligible and looking at a cancelled
     * drive is better served by being told the drive is off than by being told
     * about their own 90-day interval.
     *
     * @return array{bool, ?string}
     */
    private function voteAvailability(
        BloodDrive $drive,
        bool $willing,
        bool $accountIsActive,
        bool $eligibleByDate,
    ): array {
        if ($willing) {
            return [false, 'You are on the list for this drive.'];
        }

        if (! $accountIsActive) {
            return [false, 'Only an active donor account can mark willingness to attend.'];
        }

        if ($drive->isCancelled()) {
            return [false, 'This drive has been cancelled.'];
        }

        if (! $drive->isUpcoming()) {
            return [false, 'This drive has already started.'];
        }

        $eligible = $eligibleByDate;

        return $eligible
            ? [true, null]
            : [false, 'You are not eligible to donate on this drive\'s date.'];
    }

    /**
     * The three time phases R5.3 derives from the clock. Never stored, so a
     * stale row cannot disagree with the date.
     */
    private function phase(BloodDrive $drive): string
    {
        return match (true) {
            $drive->isUpcoming() => 'Upcoming',
            $drive->isOngoing() => 'Ongoing',
            default => 'Finished',
        };
    }

    /**
     * R3.6's external link target. The venue's own coordinates when it has
     * them, falling back to its address, so the link opens the place rather than
     * a search for its name.
     */
    private function mapsQuery(BloodDrive $drive): string
    {
        return $drive->venue_latitude !== null && $drive->venue_longitude !== null
            ? sprintf('%F,%F', $drive->venue_latitude, $drive->venue_longitude)
            : $drive->complete_address;
    }
}
