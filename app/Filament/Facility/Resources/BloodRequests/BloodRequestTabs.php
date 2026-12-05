<?php

namespace App\Filament\Facility\Resources\BloodRequests;

use App\Enums\BloodRequestStatus;
use App\Models\BloodRequest;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * R5.1: the request lists are one list each in tabs, as Our Units is. Our Requests has a tab for each status a
 * request moves through, its Pending one called Needs units as on Network Requests, where the question is whether
 * other facilities can help and the statuses are grouped into those still needing units, those with units arranged,
 * and those closed. A tab only narrows the page's own query,
 * which is already limited to what the list may show.
 */
class BloodRequestTabs
{
    /** The tabs of requests still being worked, which list the emergencies first and the longest waiting next. */
    public const OPEN = ['needs_units', 'units_assigned', 'units_on_site', 'units_arranged'];

    /**
     * Our Requests: this facility's own, never an unverified facility's paper request (R5.2), which is reached from
     * the donation or the unit it was made for.
     *
     * @param  Builder<BloodRequest>  $query
     * @return Builder<BloodRequest>
     */
    public static function oursBase(Builder $query, int|string|null $facilityId): Builder
    {
        return $query->where('from_verified_bsf_id', $facilityId)->whereNull('from_unverified_bsf_id');
    }

    /**
     * Network Requests: what other facilities have published.
     *
     * @param  Builder<BloodRequest>  $query
     * @return Builder<BloodRequest>
     */
    public static function networkBase(Builder $query, int|string|null $facilityId): Builder
    {
        return $query->where('from_verified_bsf_id', '!=', $facilityId)->whereNotNull('published_at');
    }

    /**
     * @return array<string, Tab>
     */
    public static function ours(): array
    {
        return [
            'all' => Tab::make('All'),
            'needs_units' => self::tab('Needs units', [BloodRequestStatus::Pending]),
            'units_assigned' => self::tab('Units assigned', [BloodRequestStatus::UnitsAssigned]),
            'units_on_site' => self::tab('Units on site', [BloodRequestStatus::UnitsOnSite]),
            'done' => self::tab('Done', [BloodRequestStatus::Done]),
            'cancelled' => self::tab('Cancelled', [BloodRequestStatus::Cancelled]),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public static function network(): array
    {
        return [
            'all' => Tab::make('All'),
            'needs_units' => self::tab('Needs units', [BloodRequestStatus::Pending]),
            'units_arranged' => self::tab('Units arranged', [BloodRequestStatus::UnitsAssigned, BloodRequestStatus::UnitsOnSite]),
            'closed' => self::tab('Closed', [BloodRequestStatus::Done, BloodRequestStatus::Cancelled]),
        ];
    }

    /**
     * @param  list<BloodRequestStatus>  $statuses
     */
    private static function tab(string $label, array $statuses): Tab
    {
        return Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn(
                (new BloodRequest)->qualifyColumn('status'),
                array_map(fn (BloodRequestStatus $status): string => $status->value, $statuses),
            ));
    }
}
