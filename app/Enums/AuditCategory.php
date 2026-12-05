<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum AuditCategory: string implements HasColor, HasIcon, HasLabel
{
    case Account = 'account';
    case Contact = 'contact';
    case Security = 'security';
    case Privacy = 'privacy';
    case Facility = 'facility';

    public function getLabel(): string
    {
        return match ($this) {
            self::Account => 'Account',
            self::Contact => 'Contact',
            self::Security => 'Security',
            self::Privacy => 'Privacy',
            self::Facility => 'Facility',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Account => 'info',
            self::Contact => 'gray',
            self::Security => 'danger',
            self::Privacy => 'warning',
            self::Facility => 'success',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Account => Heroicon::OutlinedUserCircle,
            self::Contact => Heroicon::OutlinedEnvelope,
            self::Security => Heroicon::OutlinedShieldCheck,
            self::Privacy => Heroicon::OutlinedLockClosed,
            self::Facility => Heroicon::OutlinedBuildingOffice2,
        };
    }
}
