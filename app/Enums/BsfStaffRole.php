<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum BsfStaffRole: string implements HasColor, HasIcon, HasLabel
{
    case Staff = 'STAFF';
    case Administrator = 'ADMINISTRATOR';

    public function getLabel(): string
    {
        return match ($this) {
            self::Staff => 'Staff',
            self::Administrator => 'Administrator',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Staff => 'info',
            self::Administrator => 'primary',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Staff => Heroicon::OutlinedUser,
            self::Administrator => Heroicon::OutlinedShieldCheck,
        };
    }
}
