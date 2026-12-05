<?php

namespace App\Console\Commands;

use App\Actions\ScrubAuditCopiesAction;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnonymizeDonorRecords extends Command
{
    /**
     * R2.6 — Scheduled compliance job: scrub the identity records of donors
     * whose last donation activity is over 10 years old. The identity anchor
     * is the most recent donation_attempt started_at; a donor who never had a
     * donation attempt ages out after 10 years of no identity update instead.
     *
     * Scrubbed records keep every operational field: nulls are written to the
     * profiles identity columns and to contacts.contact plus its OTP/claim
     * fields. Every audit copy referencing the affected profiles, users,
     * donors, or contacts is scrubbed through ScrubAuditCopiesAction.
     */
    protected $signature = 'donor-data:anonymize';

    protected $description = 'Anonymize donor identity records (profiles, contacts) inactive for over 10 years';

    private const RETENTION_YEARS = 10;

    public function handle(): int
    {
        $cutoff = now()->subYears(self::RETENTION_YEARS);

        $eligibleDonorIds = $this->eligibleDonorIds($cutoff);

        if ($eligibleDonorIds->isEmpty()) {
            $this->info("No donor identity records eligible for anonymization (cutoff {$cutoff->toDateString()}).");

            return Command::SUCCESS;
        }

        $subjectIds = $this->resolveSubjectIds($eligibleDonorIds);
        [$anonymizedProfiles, $anonymizedContacts] = $this->anonymize($subjectIds);
        $this->scrubAuditCopies($eligibleDonorIds, $subjectIds);

        $this->info(\sprintf(
            'Anonymized %d donor profile(s) and %d contact(s) inactive since before %s.',
            $anonymizedProfiles,
            $anonymizedContacts,
            $cutoff->toDateString()
        ));

        return Command::SUCCESS;
    }

    /**
     * R2.6 — Eligibility = (has attempt <= cutoff AND none > cutoff) OR
     * (no attempts AND updated_at <= cutoff). The whereExists/whereNotExists
     * shape is deliberate: it stays index-usable where a MAX() aggregate
     * would not be.
     */
    private function eligibleDonorIds(CarbonInterface $cutoff): Collection
    {
        return DB::table('donors as d')
            ->where(function (Builder $query) use ($cutoff): void {
                $query
                    ->whereExists(fn (Builder $q) => $q
                        ->selectRaw('1')
                        ->from('donation_attempts')
                        ->whereColumn('donor_id', 'd.id')
                        ->where('started_at', '<=', $cutoff->toDateTimeString()))
                    ->whereNotExists(fn (Builder $q) => $q
                        ->selectRaw('1')
                        ->from('donation_attempts')
                        ->whereColumn('donor_id', 'd.id')
                        ->where('started_at', '>', $cutoff->toDateTimeString()));
            })
            ->orWhere(fn (Builder $query) => $query
                ->whereNotExists(fn (Builder $q) => $q
                    ->selectRaw('1')
                    ->from('donation_attempts')
                    ->whereColumn('donor_id', 'd.id'))
                ->where('d.updated_at', '<=', $cutoff->toDateTimeString()))
            ->pluck('d.id');
    }

    /**
     * Resolve the full identity chain touched by the given donors once, so
     * every downstream step (anonymize + audit scrub) works off one set.
     *
     * @return array{0: Collection<int, int>, 1: Collection<int, int>, 2: Collection<int, int>} profile IDs, user IDs, contact IDs
     */
    private function resolveSubjectIds(Collection $donorIds): array
    {
        $profileIds = DB::table('donors')
            ->whereIn('id', $donorIds)
            ->pluck('profile_id');

        $userIds = DB::table('users')
            ->whereIn('profile_id', $profileIds)
            ->pluck('id');

        $contactIds = DB::table('contacts')
            ->whereIn('claiming_user_id', $userIds)
            ->pluck('id');

        return [$profileIds, $userIds, $contactIds];
    }

    /**
     * @param  array{0: Collection<int, int>, 1: Collection<int, int>, 2: Collection<int, int>}  $subjectIds
     * @return array{0: int, 1: int}
     */
    private function anonymize(array $subjectIds): array
    {
        [$profileIds, , $contactIds] = $subjectIds;

        $anonymizedProfiles = DB::table('profiles')
            ->whereIn('id', $profileIds)
            ->update([
                'profile_img' => null,
                'last_name' => null,
                'first_name' => null,
                'middle_name' => null,
                'suffix' => null,
                'birthdate' => null,
            ]);

        $anonymizedContacts = DB::table('contacts')
            ->whereIn('id', $contactIds)
            ->update([
                'contact' => null,
                'claim_otp' => null,
                'claim_otp_expiry' => null,
                'user_claimed_at' => null,
                'verified_at' => null,
            ]);

        return [$anonymizedProfiles, $anonymizedContacts];
    }

    /**
     * @param  array{0: Collection<int, int>, 1: Collection<int, int>, 2: Collection<int, int>}  $subjectIds
     */
    private function scrubAuditCopies(Collection $donorIds, array $subjectIds): void
    {
        [$profileIds, $userIds, $contactIds] = $subjectIds;

        $scrub = app(ScrubAuditCopiesAction::class);
        $scrub->handleMany('profiles', $profileIds->all());
        $scrub->handleMany('users', $userIds->all());
        $scrub->handleMany('donors', $donorIds->all());
        $scrub->handleMany('contacts', $contactIds->all());
    }
}
