<?php

namespace App\Filament\Facility\Widgets\Concerns;

use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveTabs;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestTabs;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitTabs;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptTabs;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

/**
 * The facility dashboard counts what its lists show: each number is a list's own tab applied to that list's own base
 * query, so a card and the list it opens cannot disagree. A widget says which of its cards the viewer may open.
 */
trait ReadsFacilityLists
{
    protected function facility(): ?BsfVerified
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof BsfVerified ? $tenant : null;
    }

    /** The units in a tab of Our Units. */
    protected function unitsIn(string $tab): int
    {
        return $this->unitsQuery($tab)->count();
    }

    /**
     * The query of a tab of Our Units, for a card that narrows it the way a filter of that list does.
     *
     * @return Builder<BloodUnit>
     */
    protected function unitsQuery(string $tab): Builder
    {
        $facility = $this->facility();
        $tabs = BloodUnitTabs::forFacility($facility);

        return isset($tabs[$tab])
            ? $tabs[$tab]->modifyQuery(BloodUnitTabs::base(BloodUnit::query(), $facility))
            : BloodUnit::query()->whereRaw('1 = 0');
    }

    /** The requests in a tab of Our Requests, or of Network Requests. */
    protected function requestsIn(string $tab, bool $network = false): int
    {
        $facilityId = $this->facility()?->getKey();
        $tabs = $network ? BloodRequestTabs::network() : BloodRequestTabs::ours();

        if (! isset($tabs[$tab])) {
            return 0;
        }

        $base = $network
            ? BloodRequestTabs::networkBase(BloodRequest::query(), $facilityId)
            : BloodRequestTabs::oursBase(BloodRequest::query(), $facilityId);

        return $tabs[$tab]->modifyQuery($base)->count();
    }

    /** The donation attempts in a tab of the Donations list. */
    protected function donationsIn(string $tab): int
    {
        $tabs = DonationAttemptTabs::forFacility();

        return isset($tabs[$tab]) ? $tabs[$tab]->modifyQuery(DonationAttemptResource::getEloquentQuery())->count() : 0;
    }

    /** The blood drives in a tab of the Blood drives list. */
    protected function drivesIn(string $tab, bool $confirmed = false): int
    {
        $tabs = BloodDriveTabs::forFacility();

        if (! isset($tabs[$tab])) {
            return 0;
        }

        $query = $tabs[$tab]->modifyQuery(BloodDriveResource::getEloquentQuery());

        return ($confirmed ? BloodDriveTabs::confirmedParticipation($query) : $query)->count();
    }

    /**
     * The emergency requests still needing units, as the list lists them with the emergency filter on: this facility's
     * own on Our Requests, or, with $network, other facilities' published ones on Network Requests.
     */
    protected function emergencyRequests(bool $network = false): int
    {
        $facilityId = $this->facility()?->getKey();

        return $network
            ? BloodRequestTabs::network()['needs_units']
                ->modifyQuery(BloodRequestTabs::networkBase(BloodRequest::query(), $facilityId))
                ->where('is_emergency', true)
                ->count()
            : BloodRequestTabs::ours()['needs_units']
                ->modifyQuery(BloodRequestTabs::oursBase(BloodRequest::query(), $facilityId))
                ->where('is_emergency', true)
                ->count();
    }

    /** Red (or the colour given) while there is something to do, grey when there is not. */
    protected function tone(int $count, string $active = 'danger'): string
    {
        return $count > 0 ? $active : 'gray';
    }

    protected function requestsUrl(string $tab, bool $network = false, array $filters = []): string
    {
        return $network
            ? BloodRequestResource::getUrl('network', ['tab' => $tab, 'filters' => $filters])
            : BloodRequestResource::getUrl('index', ['tab' => $tab, 'filters' => $filters]);
    }
}
