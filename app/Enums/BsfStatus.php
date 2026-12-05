<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum BsfStatus: string implements HasColor, HasIcon, HasLabel
{
    case Active = 'ACTIVE';
    case Suspended = 'SUSPENDED';
    case Decommissioned = 'DECOMMISSIONED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Suspended => 'Suspended',
            self::Decommissioned => 'Decommissioned',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Suspended => 'warning',
            self::Decommissioned => 'gray',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Active => Heroicon::OutlinedCheckCircle,
            self::Suspended => Heroicon::OutlinedExclamationTriangle,
            self::Decommissioned => Heroicon::OutlinedPower,
        };
    }
}
