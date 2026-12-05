<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum DonorAccountStatus: string implements HasColor, HasIcon, HasLabel
{
    case Active = 'ACTIVE';
    case Deactivated = 'DEACTIVATED';
    case Suspended = 'SUSPENDED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Deactivated => 'Deactivated',
            self::Suspended => 'Suspended',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Deactivated => 'gray',
            self::Suspended => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Active => Heroicon::OutlinedCheckCircle,
            self::Deactivated => Heroicon::OutlinedNoSymbol,
            self::Suspended => Heroicon::OutlinedExclamationTriangle,
        };
    }
}
