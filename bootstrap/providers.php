<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\DonorPanelProvider;
use App\Providers\Filament\FacilityPanelProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    FacilityPanelProvider::class,
    DonorPanelProvider::class,
];
