<?php

namespace App\Console\Commands;

use App\Actions\ScrubAuditCopiesAction;
use App\Models\DonationAttempt;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnonymizePersonnelRecords extends Command
{
    /**
     * R3.8 / R2.6 — Scheduled compliance job: take a facility's personnel names off the
     * donation attempts once the person has done nothing for over 10 years.
     *
     * The anchor is the person's last activity, the most recent donation attempt (`started_at`)
     * that names them in any of the five "by" fields, the same anchor the donor job uses for a
     * donor. When it is over 10 years old, every attempt that names the person has the name and
     * the pointer to the person set to NULL, and nothing else on the attempt changes; the query
     * builder's update() leaves `updated_at` and `version` as they were.
     *
     * Then the roster entries that have served their purpose are deleted: a person without an
     * account whom no attempt names any more, when they were just anonymized, or have been blocked
     * on the list, or the entry itself has gone unchanged for 10 years. An entry tied to a staff
     * account is kept, since the account supplies the name. The `audits` rows about a deleted entry
     * (renamed, merged, tied, blocked) lose their description and details through
     * ScrubAuditCopiesAction; the rows themselves stay.
     */
    protected $signature = 'personnel-data:anonymize';

    protected $description = 'Anonymize personnel names on donation attempts when the person has been inactive for over 10 years';

    private const RETENTION_YEARS = 10;

    public function __construct(private readonly ScrubAuditCopiesAction $audits)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $cutoff = now()->subYears(self::RETENTION_YEARS);

        [$people, $attempts, $deleted] = DB::transaction(function () use ($cutoff): array {
            $inactive = $this->inactivePersonIds($cutoff);
            $attempts = $this->scrubAttempts($inactive);
            $deleted = $this->deleteSpentEntries($inactive, $cutoff);

            $this->audits->handleMany('facility_personnel', $deleted->all());

            return [$inactive->count(), $attempts, $deleted->count()];
        });

        $this->info(\sprintf(
            'Took the names of %d inactive person(s) off %d donation attempt field(s) and deleted %d roster entr%s (cutoff %s).',
            $people,
            $attempts,
            $deleted,
            $deleted === 1 ? 'y' : 'ies',
            $cutoff->toDateString()
        ));

        return Command::SUCCESS;
    }

    /**
     * People whose latest attempt naming them is at or before the cutoff. Grouping the five
     * pointers as one set keeps a person who is busy as a collector from being cleared because
     * they have not interviewed lately.
     *
     * @return Collection<int, int>
     */
    private function inactivePersonIds(CarbonInterface $cutoff): Collection
    {
        $named = null;

        foreach (DonationAttempt::PERSONNEL_COLUMNS as $column) {
            $query = DB::table('donation_attempts')
                ->selectRaw("{$column}_personnel_id as person_id, started_at")
                ->whereNotNull("{$column}_personnel_id");

            $named = $named === null ? $query : $named->unionAll($query);
        }

        // A blood request they are the physician of is activity too, dated when it was made.
        $named->unionAll(DB::table('blood_requests')
            ->selectRaw('physician_personnel_id as person_id, requested_at as started_at')
            ->whereNotNull('physician_personnel_id'));

        return DB::query()
            ->fromSub($named, 'named')
            ->select('person_id')
            ->groupBy('person_id')
            ->havingRaw('max(started_at) <= ?', [$cutoff->toDateTimeString()])
            ->pluck('person_id')
            ->map(fn ($id): int => (int) $id);
    }

    /** @param Collection<int, int> $inactive */
    private function scrubAttempts(Collection $inactive): int
    {
        $changed = 0;

        foreach ($inactive->chunk(500) as $chunk) {
            foreach (DonationAttempt::PERSONNEL_COLUMNS as $column) {
                $changed += DB::table('donation_attempts')
                    ->whereIn("{$column}_personnel_id", $chunk->all())
                    ->update([$column => null, "{$column}_personnel_id" => null]);
            }

            // The query builder, as above: the request's `updated_at` is what its own retention counts from.
            $changed += DB::table('blood_requests')
                ->whereIn('physician_personnel_id', $chunk->all())
                ->update(['physician' => null, 'physician_personnel_id' => null]);
        }

        return $changed;
    }

    /**
     * @param  Collection<int, int>  $inactive
     * @return Collection<int, int> the ids deleted
     */
    private function deleteSpentEntries(Collection $inactive, CarbonInterface $cutoff): Collection
    {
        $spent = DB::table('facility_personnel as p')
            ->whereNull('p.bsf_staff_account_id')
            ->where(function (Builder $query): void {
                foreach (DonationAttempt::PERSONNEL_COLUMNS as $column) {
                    $query->whereNotExists(fn (Builder $q) => $q
                        ->selectRaw('1')
                        ->from('donation_attempts as a')
                        ->whereColumn("a.{$column}_personnel_id", 'p.id'));
                }

                $query->whereNotExists(fn (Builder $q) => $q
                    ->selectRaw('1')
                    ->from('blood_requests as r')
                    ->whereColumn('r.physician_personnel_id', 'p.id'));
            })
            ->where(function (Builder $query) use ($inactive, $cutoff): void {
                $query->whereNotNull('p.blocked_at')
                    ->orWhere('p.updated_at', '<=', $cutoff->toDateTimeString());

                if ($inactive->isNotEmpty()) {
                    $query->orWhereIn('p.id', $inactive->all());
                }
            });

        $ids = $spent->pluck('p.id')->map(fn ($id): int => (int) $id);

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('facility_personnel')->whereIn('id', $chunk->all())->delete();
        }

        return $ids;
    }
}
