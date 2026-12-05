<?php

namespace App\Support\Progression;

use Filament\Support\Icons\Heroicon;

/**
 * What a progression shows for one record: its steps in order, and how the record ended when it has (null while it is still
 * going). The same shape for a donation attempt, a blood unit and, later, a request or a batch.
 */
final readonly class Progression
{
    /**
     * @param  list<ProgressionStep>  $steps
     * @param  array{label: string, icon: Heroicon, color: string}|null  $outcome
     */
    public function __construct(
        public array $steps,
        public ?array $outcome = null,
    ) {}
}
