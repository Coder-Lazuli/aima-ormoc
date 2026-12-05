<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\Physicians\PhysicianResource;

/** R8.3, R3.8 (drafted, B168): the facility's physicians. */
class PhysicianSearch extends PersonnelSearch
{
    public function label(): string
    {
        return 'Physicians';
    }

    protected function resource(): string
    {
        return PhysicianResource::class;
    }

    protected function key(): string
    {
        return 'physicians';
    }

    protected function kindLabel(): string
    {
        return 'Physician';
    }
}
