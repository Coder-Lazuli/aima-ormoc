<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum BsfKind: string implements HasColor, HasLabel
{
    case BloodBank = 'BLOOD_BANK';
    case BloodStation = 'BLOOD_STATION';

    public function getLabel(): string
    {
        return match ($this) {
            self::BloodBank => 'Blood Bank',
            self::BloodStation => 'Blood Station',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::BloodBank => 'primary',
            self::BloodStation => 'info',
        };
    }

    // public function getIcon(): Heroicon
    // {
    //     return match ($this) {
    //         self::BloodBank => Heroicon::OutlinedBuildingLibrary,
    //         self::BloodStation => Heroicon::OutlinedBuildingOffice2,
    //     };
    // }
}
