<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;

/** R8.3, R3.8 (drafted, B168): the facility's other personnel. */
class OtherPersonnelSearch extends PersonnelSearch
{
    public function label(): string
    {
        return 'Other personnel';
    }

    protected function resource(): string
    {
        return FacilityPersonnelResource::class;
    }

    protected function key(): string
    {
        return 'personnel';
    }

    protected function kindLabel(): string
    {
        return 'Other personnel';
    }
}
