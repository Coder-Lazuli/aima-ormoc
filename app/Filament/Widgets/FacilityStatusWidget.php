<?php

namespace App\Filament\Widgets;

use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\DetailListWidget;

class FacilityStatusWidget extends DetailListWidget
{
    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.facility-status';

    protected ?string $heading = 'Facility status';

    /** @return list<Detail> */
    protected function getDetails(): array
    {
        return [
            Detail::make('Suspended Facilities', BsfVerified::query()->where('status', BsfStatus::Suspended->value)->count())
                ->url(BsfVerifiedResource::getUrl('index', ['filters' => ['status' => ['value' => BsfStatus::Suspended->value]]])),
            Detail::make('Unverified Facilities', BsfUnverified::query()->notPromoted()->count())
                ->url(UnverifiedFacilityResource::getUrl('index')),
        ];
    }
}
