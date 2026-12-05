<?php

namespace App\Filament\Infolist\Components;

use App\Models\BloodBatch;
use App\Services\BloodUnits\BatchProgression;
use App\Support\Progression\Progression;
use Filament\Infolists\Components\Entry;

/**
 * R4.2.12 (drafted) - where a batch stands between its sender and its receiver, in the shared progression list. Presentational:
 * the steps come from BatchProgression, as the sender's page reads them or the receiver's (`forSender`). It holds no state.
 */
class BatchProgressionEntry extends Entry
{
    protected string $view = 'filament.facility.infolist.batch-progression-entry';

    private bool $forSender = true;

    private ?Progression $progression = null;

    public function forSender(bool $forSender = true): static
    {
        $this->forSender = $forSender;

        return $this;
    }

    public function progression(): Progression
    {
        $record = $this->getRecord();

        return $this->progression ??= $record instanceof BloodBatch
            ? app(BatchProgression::class)->for($record, $this->forSender)
            : new Progression([]);
    }
}
