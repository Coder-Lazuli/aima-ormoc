<?php

namespace App\Services\Search;

use App\Filament\Facility\Pages\NetworkStock;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Facility\Resources\Physicians\PhysicianResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use BackedEnum;
use Illuminate\Contracts\Support\Htmlable;

/**
 * R8.3 (drafted, B168): the icon of each group in the header search, which is the icon of the sidebar item the group's results belong
 * to, so a result is known by the same picture as its list. The panel draws these into the page once; the search answer carries only the group's key.
 */
final class SearchIcons
{
    /** @return array<string, string|BackedEnum|Htmlable|null> group key => icon */
    public static function facility(): array
    {
        return [
            'requests' => BloodRequestResource::getNavigationIcon(),
            'network_requests' => BloodRequestResource::getNavigationIcon(),
            'units' => BloodUnitResource::getNavigationIcon(),
            'inbound_batches' => InboundBatchResource::getNavigationIcon(),
            'outbound_batches' => OutboundBatchResource::getNavigationIcon(),
            'drives' => BloodDriveResource::getNavigationIcon(),
            'donors' => DonorResource::getNavigationIcon(),
            'patients' => PatientResource::getNavigationIcon(),
            'physicians' => PhysicianResource::getNavigationIcon(),
            'personnel' => FacilityPersonnelResource::getNavigationIcon(),
            'staff' => FacilityAccountResource::getNavigationIcon(),
            'facilities' => NetworkStock::getNavigationIcon(),
        ];
    }

    /** @return array<string, string|BackedEnum|Htmlable|null> group key => icon */
    public static function admin(): array
    {
        return [
            'people' => AccountResource::getNavigationIcon(),
            'facilities' => BsfVerifiedResource::getNavigationIcon(),
        ];
    }
}
