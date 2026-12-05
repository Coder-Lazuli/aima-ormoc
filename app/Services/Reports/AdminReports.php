<?php

namespace App\Services\Reports;

use App\Enums\AuditCategory;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\DonorAccountStatus;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Filament\Resources\Users\Accounts\AccountTabs;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\DonorAccount;
use App\Models\User;
use App\Support\Label;
use App\Support\ReportRange;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * R7.9 - the app administrator's reports, as counts only: accounts, facilities and audit activity.
 *
 * Nothing here names a person or a facility. The audit report reads counts of action types and categories and never an
 * entry's actor, subject, description or details, so it cannot show what R7.3 masks; the one entry detail looked at is
 * whether a password reset was the first password (an activation). No donation, unit or request figure belongs here
 * (R7.4).
 *
 * A report is `['summary' => list<array{label, count}>, 'tables' => list<array{title, columns, rows, totals?}>]`.
 */
class AdminReports
{
    /** The longest range reported by day; longer reads by month. */
    public const DAYS_BY_DAY = 62;

    /**
     * People with an account, the Users list's queues, accounts by access, and what changed in the range.
     *
     * @return array{summary: list<array{label: string, count: int}>, tables: list<array<string, mixed>>}
     */
    public function accounts(User $actor, CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);

        $codes = fn (array $codes, ?callable $narrow = null): int => $this->audits($start, $end, $codes, $narrow);

        return [
            'summary' => [
                ['label' => 'People with an account', 'count' => User::query()->count()],
                ['label' => 'Awaiting activation', 'count' => $this->queue($actor, 'pending')],
                ['label' => 'With no contact', 'count' => $this->queue($actor, 'no_contact')],
                ['label' => 'With a suspended account', 'count' => $this->queue($actor, 'suspended')],
                ['label' => 'Blocked profiles', 'count' => $this->queue($actor, 'blocked')],
                ['label' => 'Accounts created in the range', 'count' => User::query()->whereBetween('created_at', [$start, $end])->count()],
                ['label' => 'Accounts activated', 'count' => $codes(['PASSWORD_RESET_COMPLETED'], fn (Builder $query) => $query->where('details->first_password', true))],
                ['label' => 'Profiles blocked', 'count' => $codes(['PROFILE_BLOCKED'])],
                ['label' => 'Profiles unblocked', 'count' => $codes(['PROFILE_UNBLOCKED'])],
                ['label' => 'Accounts suspended', 'count' => $codes(['DONOR_ACCOUNT_SUSPENDED', 'BSF_STAFF_ACCOUNT_SUSPENDED', 'APP_ADMIN_ACCOUNT_SUSPENDED'])],
                ['label' => 'Accounts reactivated', 'count' => $codes(['DONOR_ACCOUNT_REACTIVATED', 'BSF_STAFF_ACCOUNT_REACTIVATED', 'APP_ADMIN_ACCOUNT_REACTIVATED'])],
            ],
            'tables' => [$this->byAccess()],
        ];
    }

    /**
     * Verified facilities by kind and status, outside facilities waiting, and what changed in the range.
     *
     * @return array{summary: list<array{label: string, count: int}>, tables: list<array<string, mixed>>}
     */
    public function facilities(CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);

        $codes = fn (array $codes): int => $this->audits($start, $end, $codes);

        $statuses = [BsfStatus::Active, BsfStatus::Suspended, BsfStatus::Decommissioned];
        $counts = BsfVerified::query()->toBase()
            ->selectRaw('kind, status, count(*) as n')
            ->groupBy('kind', 'status')
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->kind.'|'.$row->status => (int) $row->n]);

        $rows = [];
        $totals = array_fill_keys(array_map(fn (BsfStatus $status): string => $status->value, $statuses), 0);

        foreach ([BsfKind::BloodBank, BsfKind::BloodStation] as $kind) {
            $cells = array_map(fn (BsfStatus $status): int => $counts->get($kind->value.'|'.$status->value, 0), $statuses);
            $rows[] = [$kind->getLabel(), ...$cells, array_sum($cells)];

            foreach ($statuses as $position => $status) {
                $totals[$status->value] += $cells[$position];
            }
        }

        return [
            'summary' => [
                ['label' => 'Outside facilities waiting to be verified', 'count' => BsfUnverified::query()->notPromoted()->count()],
                ['label' => 'Outside facilities added', 'count' => BsfUnverified::query()->whereBetween('created_at', [$start, $end])->count()],
                ['label' => 'Facilities verified', 'count' => BsfUnverified::query()->whereBetween('promoted_at', [$start, $end])->count()],
                ['label' => 'Verified facilities added directly', 'count' => BsfVerified::query()->whereBetween('created_at', [$start, $end])->count()],
                ['label' => 'Facilities suspended', 'count' => $codes(['FACILITY_SUSPENDED'])],
                ['label' => 'Facilities reactivated', 'count' => $codes(['FACILITY_REACTIVATED'])],
                ['label' => 'Facilities decommissioned', 'count' => $codes(['FACILITY_DECOMMISSION_FINISHED'])],
            ],
            'tables' => [[
                'title' => 'Verified facilities, by kind and status',
                'columns' => ['Kind', ...array_map(fn (BsfStatus $status): string => $status->getLabel(), $statuses), 'Total'],
                'rows' => $rows,
                'totals' => ['Total', ...array_values($totals), array_sum($totals)],
            ]],
        ];
    }

    /**
     * Audit events recorded in the range: in all, by category, by action type and over time.
     *
     * @return array{summary: list<array{label: string, count: int}>, tables: list<array<string, mixed>>}
     */
    public function audit(CarbonInterface $from, CarbonInterface $to): array
    {
        [$start, $end] = ReportRange::bounds($from, $to);

        $events = fn (): Builder => Audit::query()->whereBetween('audits.created_at', [$start, $end]);

        $byCategory = $events()->toBase()
            ->join('audit_action_types as a', 'a.id', '=', 'audits.action_id')
            ->selectRaw('a.category as category, count(*) as n')
            ->groupBy('a.category')
            ->pluck('n', 'category');

        $categories = array_map(
            fn (AuditCategory $category): array => [$category->getLabel(), (int) ($byCategory[$category->value] ?? 0)],
            AuditCategory::cases(),
        );

        $byType = $events()->toBase()
            ->join('audit_action_types as a', 'a.id', '=', 'audits.action_id')
            ->selectRaw('a.code as code, a.category as category, count(*) as n')
            ->groupBy('a.code', 'a.category')
            ->orderByDesc('n')
            ->orderBy('a.code')
            ->get()
            ->map(fn (object $row): array => [Label::of($row->code), AuditCategory::tryFrom($row->category)?->getLabel() ?? $row->category, (int) $row->n])
            ->all();

        $total = (int) $byCategory->sum();

        return [
            'summary' => [
                ['label' => 'Events recorded', 'count' => $total],
                ['label' => 'Security events', 'count' => (int) ($byCategory[AuditCategory::Security->value] ?? 0)],
            ],
            'tables' => array_values(array_filter([
                ['title' => 'Events by category', 'columns' => ['Category', 'Events'], 'rows' => $categories, 'totals' => ['Total', $total]],
                $byType === [] ? null : ['title' => 'Events by action type', 'columns' => ['Action', 'Category', 'Events'], 'rows' => $byType],
                $this->overTime($start, $end),
            ])),
        ];
    }

    /**
     * One of the Users list's own queues, counted by its own tab so a figure and the list cannot disagree (R7.6).
     */
    private function queue(User $actor, string $tab): int
    {
        $tabs = AccountTabs::forActor($actor);

        return isset($tabs[$tab]) ? $tabs[$tab]->modifyQuery(AccountResource::getEloquentQuery())->count() : 0;
    }

    /**
     * Accounts by access: each kind and how many are active, deactivated (donors only) and suspended.
     *
     * @return array<string, mixed>
     */
    private function byAccess(): array
    {
        $donors = DonorAccount::query()->toBase()->selectRaw('active_status as status, count(*) as n')->groupBy('active_status')->pluck('n', 'status');

        $staffOf = fn (BsfKind $kind) => BsfStaffAccount::query()->toBase()
            ->join('bsf_verified as f', 'f.id', '=', 'bsf_staff_accounts.bsf_verified_id')
            ->where('f.kind', $kind->value)
            ->selectRaw('bsf_staff_accounts.suspended as suspended, count(*) as n')
            ->groupBy('bsf_staff_accounts.suspended')
            ->pluck('n', 'suspended');

        $admins = AppAdminAccount::query()->toBase()->selectRaw('suspended, count(*) as n')->groupBy('suspended')->pluck('n', 'suspended');

        $banks = $staffOf(BsfKind::BloodBank);
        $stations = $staffOf(BsfKind::BloodStation);

        $row = fn (string $label, int $active, int $deactivated, int $suspended): array => [$label, $active, $deactivated, $suspended, $active + $deactivated + $suspended];

        $rows = [
            $row(
                'Donor accounts',
                (int) ($donors[DonorAccountStatus::Active->value] ?? 0),
                (int) ($donors[DonorAccountStatus::Deactivated->value] ?? 0),
                (int) ($donors[DonorAccountStatus::Suspended->value] ?? 0),
            ),
            $row('Blood bank staff', (int) ($banks[0] ?? 0), 0, (int) ($banks[1] ?? 0)),
            $row('Blood station staff', (int) ($stations[0] ?? 0), 0, (int) ($stations[1] ?? 0)),
            $row('App administrators', (int) ($admins[0] ?? 0), 0, (int) ($admins[1] ?? 0)),
        ];

        return [
            'title' => 'Accounts, by access and state',
            'columns' => ['Access', 'Active', 'Deactivated', 'Suspended', 'Total'],
            'rows' => $rows,
            'totals' => ['Total', ...array_map(fn (int $column): int => array_sum(array_column($rows, $column)), [1, 2, 3, 4])],
        ];
    }

    /**
     * Events per day for a range of up to DAYS_BY_DAY days, otherwise per month, every period of the range shown.
     *
     * @return array<string, mixed>
     */
    private function overTime(CarbonInterface $start, CarbonInterface $end): array
    {
        $byDay = $start->diffInDays($end) < self::DAYS_BY_DAY;
        $format = $byDay ? '%Y-%m-%d' : '%Y-%m';

        $counts = Audit::query()->toBase()
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw("DATE_FORMAT(created_at, '$format') as period, count(*) as n")
            ->groupBy('period')
            ->pluck('n', 'period');

        $rows = [];
        $at = CarbonImmutable::instance($start)->startOfDay();

        while ($at->lessThanOrEqualTo($end)) {
            $rows[] = [$at->format($byDay ? 'M j, Y' : 'F Y'), (int) ($counts[$at->format($byDay ? 'Y-m-d' : 'Y-m')] ?? 0)];
            $at = $byDay ? $at->addDay() : $at->addMonthNoOverflow()->startOfMonth();
        }

        return ['title' => $byDay ? 'Events by day' : 'Events by month', 'columns' => [$byDay ? 'Day' : 'Month', 'Events'], 'rows' => $rows];
    }

    /**
     * Audit entries of the given action codes in the range, optionally narrowed (the only entry detail read is whether a
     * password reset was a first password).
     *
     * @param  list<string>  $codes
     * @param  (callable(Builder): mixed)|null  $narrow
     */
    private function audits(CarbonInterface $start, CarbonInterface $end, array $codes, ?callable $narrow = null): int
    {
        return Audit::query()
            ->whereBetween('created_at', [$start, $end])
            ->whereHas('action', fn (Builder $action): Builder => $action->whereIn('code', $codes))
            ->when($narrow !== null, fn (Builder $query): Builder => tap($query, $narrow))
            ->count();
    }
}
