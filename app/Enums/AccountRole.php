<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AccountRole: string implements HasColor, HasLabel
{
    case AppAdministrator = 'APP_ADMINISTRATOR';
    case BloodBankAdministrator = 'BLOOD_BANK_ADMINISTRATOR';
    case BloodBankStaff = 'BLOOD_BANK_STAFF';
    case BloodStationAdministrator = 'BLOOD_STATION_ADMINISTRATOR';
    case BloodStationStaff = 'BLOOD_STATION_STAFF';
    case Donor = 'DONOR';
    case All = 'ALL';

    public function getLabel(): string
    {
        return match ($this) {
            self::AppAdministrator => 'App administrator',
            self::BloodBankAdministrator => 'Blood bank administrator',
            self::BloodBankStaff => 'Blood bank staff',
            self::BloodStationAdministrator => 'Blood station administrator',
            self::BloodStationStaff => 'Blood station staff',
            self::Donor => 'Donor',
            self::All => 'All roles',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::AppAdministrator => 'primary',
            self::BloodBankAdministrator, self::BloodStationAdministrator => 'success',
            self::BloodBankStaff, self::BloodStationStaff => 'info',
            self::Donor => 'gray',
            self::All => 'gray',
        };
    }
}
