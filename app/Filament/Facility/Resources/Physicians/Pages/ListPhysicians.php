<?php

namespace App\Filament\Facility\Resources\Physicians\Pages;

use App\Filament\Facility\Resources\FacilityPersonnel\Pages\ListFacilityPersonnel;
use App\Filament\Facility\Resources\Physicians\PhysicianResource;

/** R3.8, R5.1 (drafted, B166): the list of the facility's physicians, the page of the other personnel for physicians. */
class ListPhysicians extends ListFacilityPersonnel
{
    protected static string $resource = PhysicianResource::class;

    protected static ?string $title = 'Physicians';

    protected ?string $subheading = 'Manage the physicians a blood request can name as having ordered it. Staff choose them on the request form, and add a physician there too.';
}
