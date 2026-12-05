<?php

namespace App\Services\Reports;

use App\Enums\BloodComponent;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitTabs;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Services\InventoryAvailability;
use App\Support\BloodTypeOptions;
use App\Support\ReportRange;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * R7.8 - the facility's reports, as counts only.
 *
 * Nothing here names a donor, a patient or a staff member, or carries a serial number or a reference, and nothing is
 * derived from a screening result: a discard is Expired or Staff, never by a test that failed it (R7.7). Every report is
 * the facility's own records (R7.4), read when asked and not stored.
 *
 * Events (collected, issued, discarded...) are read from `blood_unit_timeline` by the time the entry records
 * (`occured_at`, R7.5), for the facility's own custody periods, skipping a voided entry. Stock reads the same scopes the
 * Our Units tabs do, so a report and its list agree (R7.6).
 *
 * A report is `['summary' => list<array{label, count}>, 'matrices' => list<array{title, matrix}>]`, plus the figures of
 * its own kind; a matrix is blood group by component, see matrix().
 */
class FacilityReports
{
    public function __construct(private readonly InventoryAvailability $availability) {}

    /**
     * Units held now, by blood group and component, and how they stand.
     *
     * @return array{summary: list<array{label: string, count: int}>, matrices: list<array{title: string, matrix: array<string, mixed>}>}
     */
    public function stock(BsfVerified $facility): array
    {
        $id = $facility->getKey();

        $held = fn (): Builder => BloodUnit::query()->withoutGlobalScopes()->where(fn (Builder $any): Builder => $any
            ->where(fn (Builder $stored): Builder => $this->shelf($stored, $id))
            ->orWhere(fn (Builder $quarantined): Builder => BloodUnitTabs::quarantinedProcessing($quarantined, $id))
            ->orWhere(fn (Builder $discard): Builder => BloodUnitTabs::toDiscard($discard, $id)));

        $available = fn (): Builder => $this->availability->availableUnits($id);

        return [
            'summary' => [
                ['label' => 'Units held', 'count' => $held()->count()],
                ['label' => 'Available', 'count' => $available()->count()],
                ['label' => 'Reserved', 'count' => $this->shelf(BloodUnit::query()->withoutGlobalScopes(), $id)
                    ->where(fn (Builder $reserved): Builder => $reserved->whereNotNull('batch_id')->orWhereNotNull('request_unit_id'))
                    ->count()],
                ['label' => 'Quarantined and processing', 'count' => BloodUnitTabs::quarantinedProcessing(BloodUnit::query()->withoutGlobalScopes(), $id)->count()],
                ['label' => 'Awaiting discard', 'count' => BloodUnitTabs::toDiscard(BloodUnit::query()->withoutGlobalScopes(), $id)->count()],
                ['label' => 'Available, expiring within 7 days', 'count' => $available()->where('expiration', '<=', now()->addDays(7))->count()],
            ],
            'matrices' => [
                ['title' => 'Units held', 'matrix' => $this->matrix($this->grouped($held()))],
            ],
        ];
    }

    /**
     * Donations at the bank and units collected, in the range. Blood banks only (R4.4).
     *
     * @return array{summary: list<array{label: string, count: int}>, places: list<array{place: string, started: int, donated: int, deferred: int, cancelled: int}>, matrices: list<array{title: string, matrix: array<string, mixed>}>}
     */
    public function collections(BsfVerified $facility, CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);
        $attempts = fn (): QueryBuilder => DB::table('donation_attempts')->where('blood_bank_id', $facility->getKey());

        $count = fn (string $column, array $statuses, bool $atDrive): int => $attempts()
            ->when($statuses !== [], fn (QueryBuilder $query) => $query->whereIn('status', $statuses))
            ->whereBetween($column, [$start, $end])
            ->when($atDrive, fn (QueryBuilder $query) => $query->whereNotNull('from_blood_drive_id'), fn (QueryBuilder $query) => $query->whereNull('from_blood_drive_id'))
            ->count();

        $donated = [DonationAttemptStatus::Donated->value];
        $deferred = [DonationAttemptStatus::Deferred->value];
        $cancelled = [DonationAttemptStatus::DonorCancelled->value, DonationAttemptStatus::BloodBankCancelled->value];

        $places = [];

        foreach ([false => 'At the blood bank', true => 'At a blood drive'] as $atDrive => $label) {
            $places[] = [
                'place' => $label,
                'started' => $count('started_at', [], (bool) $atDrive),
                'donated' => $count('ended_at', $donated, (bool) $atDrive),
                'deferred' => $count('ended_at', $deferred, (bool) $atDrive),
                'cancelled' => $count('ended_at', $cancelled, (bool) $atDrive),
            ];
        }

        $collected = $this->unitEvents($facility, [BloodUnitAction::Collected], $start, $end);

        return [
            'summary' => [
                ['label' => 'Donations started', 'count' => array_sum(array_column($places, 'started'))],
                ['label' => 'Donated', 'count' => array_sum(array_column($places, 'donated'))],
                ['label' => 'Deferred', 'count' => array_sum(array_column($places, 'deferred'))],
                ['label' => 'Cancelled', 'count' => array_sum(array_column($places, 'cancelled'))],
            ],
            'places' => $places,
            'matrices' => [
                ['title' => 'Units collected', 'matrix' => $this->matrix($this->grouped($collected))],
            ],
        ];
    }

    /**
     * Units issued, returned unopened, transferred out and received, in the range.
     *
     * @return array{summary: list<array{label: string, count: int}>, matrices: list<array{title: string, matrix: array<string, mixed>}>}
     */
    public function movement(BsfVerified $facility, CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);

        $measures = [
            'Issued' => $this->unitEvents($facility, [BloodUnitAction::Issued], $start, $end),
            'Returned unopened' => $this->unitEvents($facility, [BloodUnitAction::ReturnedUnopened], $start, $end),
            // The entry does not say whether it went to a facility or outside the network, so the two are one count.
            'Transferred out' => $this->unitEvents($facility, [BloodUnitAction::Transferred], $start, $end),
            // There is no receipt action of its own: a unit is Stored at the facility after another facility handed it over.
            'Received from another facility' => $this->unitEvents($facility, [BloodUnitAction::Stored], $start, $end)
                ->whereExists(fn (QueryBuilder $earlier) => $earlier->selectRaw('1')
                    ->from('blood_unit_timeline as handed')
                    ->whereColumn('handed.blood_id', 't.blood_id')
                    ->where('handed.action', BloodUnitAction::Transferred->value)
                    ->whereColumn('handed.bsf_verified_id_at_time', '!=', 't.bsf_verified_id_at_time')
                    ->whereColumn('handed.occured_at', '<=', 't.occured_at')),
        ];

        return $this->measured($measures);
    }

    /**
     * Units discarded in the range, by cause: Expired (the unit had expired) or Staff (whatever reason staff gave).
     * A unit discarded after a failed screening is under Staff and never named as such (R7.7).
     *
     * @return array{summary: list<array{label: string, count: int}>, matrices: list<array{title: string, matrix: array<string, mixed>}>}
     */
    public function discards(BsfVerified $facility, CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);

        $expired = fn (QueryBuilder $earlier) => $earlier->selectRaw('1')
            ->from('blood_unit_timeline as lapsed')
            ->whereColumn('lapsed.blood_id', 't.blood_id')
            ->where('lapsed.action', BloodUnitAction::Expired->value);

        return $this->measured([
            'Expired' => $this->unitEvents($facility, [BloodUnitAction::Discarded], $start, $end)->whereExists($expired),
            'Discarded by staff' => $this->unitEvents($facility, [BloodUnitAction::Discarded], $start, $end)->whereNotExists($expired),
        ]);
    }

    /**
     * The facility's own requests (paper included): made, filled, cancelled and still open in the range, the emergencies
     * among those made, and the median time to fill. A request has no filled time of its own, so it is the time of its
     * latest slot entry.
     *
     * @return array{summary: list<array{label: string, count: int}>, median_minutes: int|null}
     */
    public function requests(BsfVerified $facility, CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);

        $own = fn (): QueryBuilder => DB::table('blood_requests as r')->where('r.from_verified_bsf_id', $facility->getKey());
        $lastEvent = '(select max(s.occured_at) from request_unit_timeline s where s.blood_request_id = r.id and s.request_unit_id is not null)';

        $made = $own()->whereBetween('r.requested_at', [$start, $end]);
        $open = [BloodRequestStatus::Pending->value, BloodRequestStatus::UnitsAssigned->value, BloodRequestStatus::UnitsOnSite->value];

        $closedIn = fn (BloodRequestStatus $status): QueryBuilder => $own()
            ->where('r.status', $status->value)
            ->whereRaw("$lastEvent between ? and ?", [$start, $end]);

        $filled = $closedIn(BloodRequestStatus::Done)->selectRaw("r.requested_at, $lastEvent as closed_at")->get();

        $minutes = $filled
            ->map(fn (object $row): int => (int) round((strtotime((string) $row->closed_at) - strtotime((string) $row->requested_at)) / 60))
            ->sort()
            ->values();

        return [
            'summary' => [
                ['label' => 'Requests made', 'count' => (clone $made)->count()],
                ['label' => 'Emergencies among those made', 'count' => (clone $made)->where('r.is_emergency', true)->count()],
                ['label' => 'Filled', 'count' => $filled->count()],
                ['label' => 'Cancelled', 'count' => $closedIn(BloodRequestStatus::Cancelled)->count()],
                ['label' => 'Made and still open', 'count' => (clone $made)->whereIn('r.status', $open)->count()],
            ],
            'median_minutes' => $this->median($minutes),
        ];
    }

    /**
     * A facility's units on the shelf, not past due: the Stored tab's units plus the ones reserved for another facility.
     *
     * @param  Builder<BloodUnit>  $query
     * @return Builder<BloodUnit>
     */
    private function shelf(Builder $query, int|string $facilityId): Builder
    {
        return $query->where('kept_by_verified_bsf', $facilityId)
            ->notPastDue()
            ->where('status', BloodUnitStatus::Stored->value);
    }

    /**
     * The facility's own timeline entries of the given actions in the range, one row per entry, with the unit's group
     * and component for counting. Voided entries are not events.
     *
     * @param  list<BloodUnitAction>  $actions
     */
    private function unitEvents(BsfVerified $facility, array $actions, CarbonInterface $start, CarbonInterface $end): QueryBuilder
    {
        return DB::table('blood_unit_timeline as t')
            ->join('blood_units as u', 'u.serial_number', '=', 't.blood_id')
            ->where('t.bsf_verified_id_at_time', $facility->getKey())
            ->whereIn('t.action', array_map(fn (BloodUnitAction $action): string => $action->value, $actions))
            ->whereNull('t.voided_at')
            ->whereBetween('t.occured_at', [$start, $end]);
    }

    /**
     * @param  array<string, QueryBuilder>  $measures
     * @return array{summary: list<array{label: string, count: int}>, matrices: list<array{title: string, matrix: array<string, mixed>}>}
     */
    private function measured(array $measures): array
    {
        $summary = [];
        $matrices = [];

        foreach ($measures as $label => $events) {
            $rows = $this->grouped($events);
            $matrix = $this->matrix($rows);
            $summary[] = ['label' => $label, 'count' => $matrix['total']];
            $matrices[] = ['title' => $label, 'matrix' => $matrix];
        }

        return ['summary' => $summary, 'matrices' => $matrices];
    }

    /**
     * Counts by blood type, Rh factor and component.
     *
     * @param  Builder<BloodUnit>|QueryBuilder  $query  a unit query, or a timeline-and-unit query (aliases `u`)
     * @return Collection<int, object{type: string, rh_factor: string, component: string, n: int|string}>
     */
    private function grouped(Builder|QueryBuilder $query): Collection
    {
        $prefix = $query instanceof QueryBuilder ? 'u.' : '';

        // Plain rows, so a model's casts never turn a group or a component into an enum before it is counted.
        return ($query instanceof Builder ? $query->toBase() : $query)
            ->selectRaw("{$prefix}type as type, {$prefix}rh_factor as rh_factor, {$prefix}component as component, count(*) as n")
            ->groupBy("{$prefix}type", "{$prefix}rh_factor", "{$prefix}component")
            ->get();
    }

    /**
     * Eight blood groups by four components, with row and column totals.
     *
     * @param  Collection<int, object{type: string, rh_factor: string, component: string, n: int|string}>  $rows
     * @return array{columns: array<string, string>, rows: array<string, array{label: string, cells: array<string, int>, total: int}>, totals: array<string, int>, total: int}
     */
    private function matrix(Collection $rows): array
    {
        $columns = collect(BloodComponent::cases())->mapWithKeys(fn (BloodComponent $component): array => [$component->value => $component->getLabel()])->all();
        $counts = $rows->groupBy(fn (object $row): string => $row->type.'|'.$row->rh_factor);

        $matrix = ['columns' => $columns, 'rows' => [], 'totals' => array_fill_keys(array_keys($columns), 0), 'total' => 0];

        foreach (BloodTypeOptions::combined() as $key => $label) {
            $cells = [];

            foreach (array_keys($columns) as $component) {
                $cells[$component] = (int) ($counts->get($key)?->firstWhere('component', $component)?->n ?? 0);
                $matrix['totals'][$component] += $cells[$component];
            }

            $matrix['rows'][$key] = ['label' => $label, 'cells' => $cells, 'total' => array_sum($cells)];
            $matrix['total'] += $matrix['rows'][$key]['total'];
        }

        return $matrix;
    }

    /** @param Collection<int, int> $sorted */
    private function median(Collection $sorted): ?int
    {
        $n = $sorted->count();

        if ($n === 0) {
            return null;
        }

        return $n % 2 === 1
            ? $sorted[intdiv($n, 2)]
            : (int) round(($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2);
    }
}
