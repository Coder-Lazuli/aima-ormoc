<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum UserStatus: string implements HasColor, HasIcon, HasLabel
{
    case Unverified = 'UNVERIFIED';
    case Verified = 'VERIFIED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Unverified => 'Unverified',
            self::Verified => 'Verified',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Unverified => 'warning',
            self::Verified => 'success',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Unverified => Heroicon::OutlinedExclamationCircle,
            self::Verified => Heroicon::OutlinedCheckCircle,
        };
    }
}
