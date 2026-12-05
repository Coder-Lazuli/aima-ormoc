<?php

namespace App\Enums;

enum RoleContext: string
{
    case AppAdministrator = 'app_admin';
    case FacilityStaff = 'facility_staff';
    case Donor = 'donor';

    public function panelId(): ?string
    {
        return match ($this) {
            self::AppAdministrator => 'admin',
            self::FacilityStaff => 'facility',
            self::Donor => 'donor',
        };
    }

    public function guard(): ?string
    {
        return match ($this) {
            self::AppAdministrator => 'web',
            self::FacilityStaff => 'facility',
            self::Donor => 'donor',
        };
    }

    public static function fromPanel(string $panelId): ?self
    {
        return match ($panelId) {
            'admin' => self::AppAdministrator,
            'facility' => self::FacilityStaff,
            'donor' => self::Donor,
            default => null,
        };
    }
}
