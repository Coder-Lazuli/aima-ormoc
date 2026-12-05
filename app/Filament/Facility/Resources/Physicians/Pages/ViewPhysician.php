<?php

namespace App\Filament\Facility\Resources\Physicians\Pages;

use App\Filament\Facility\Resources\FacilityPersonnel\Pages\ViewFacilityPersonnel;
use App\Filament\Facility\Resources\Physicians\PhysicianResource;

/** R3.8, R5.1, R7.5 (drafted, B166): a physician's own page, the page of a person on the other list for a physician. */
class ViewPhysician extends ViewFacilityPersonnel
{
    protected static string $resource = PhysicianResource::class;
}
