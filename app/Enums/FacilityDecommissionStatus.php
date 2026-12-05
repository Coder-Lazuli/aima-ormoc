<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** R3.1: where a decommission stands. Running and Failed are both unfinished; only a Completed one is over. */
enum FacilityDecommissionStatus: string implements HasColor, HasLabel
{
    case Running = 'RUNNING';
    case Failed = 'FAILED';
    case Completed = 'COMPLETED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Running => 'Under way',
            self::Failed => 'Stopped',
            self::Completed => 'Completed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Running => 'warning',
            self::Failed => 'danger',
            self::Completed => 'success',
        };
    }

    public function isUnfinished(): bool
    {
        return $this !== self::Completed;
    }
}
