<?php

namespace App\Filament\Infolist\Components;

use App\Models\BloodRequest;
use App\Services\BloodRequests\RequestProgression;
use App\Support\Progression\Progression;
use Filament\Infolists\Components\Entry;

/**
 * R5.1 (drafted) - where the facility's own blood request stands, in the shared progression list. Presentational: the steps come from
 * RequestProgression, counted over the request's slots. It holds no state, and the page shows it only to the facility that made the
 * request.
 */
class RequestProgressionEntry extends Entry
{
    protected string $view = 'filament.facility.infolist.request-progression-entry';

    private ?Progression $progression = null;

    public function progression(): Progression
    {
        $record = $this->getRecord();

        return $this->progression ??= $record instanceof BloodRequest
            ? app(RequestProgression::class)->for($record)
            : new Progression([]);
    }
}
