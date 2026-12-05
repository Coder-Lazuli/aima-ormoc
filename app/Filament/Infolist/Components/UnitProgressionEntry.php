<?php

namespace App\Filament\Infolist\Components;

use App\Models\BloodUnit;
use App\Services\BloodUnits\UnitProgression;
use App\Support\Progression\Progression;
use Filament\Facades\Filament;
use Filament\Infolists\Components\Entry;

/**
 * R4.2.11 (drafted) - where a blood unit stands on its way to a patient, in the shared progression list. Presentational: the
 * steps come from UnitProgression, drawn from this facility's own history of the unit. It holds no state of its own.
 */
class UnitProgressionEntry extends Entry
{
    protected string $view = 'filament.facility.infolist.unit-progression-entry';

    private ?Progression $progression = null;

    public function progression(): Progression
    {
        $record = $this->getRecord();

        return $this->progression ??= $record instanceof BloodUnit
            ? app(UnitProgression::class)->for($record, (int) Filament::getTenant()?->getKey())
            : new Progression([]);
    }
}
