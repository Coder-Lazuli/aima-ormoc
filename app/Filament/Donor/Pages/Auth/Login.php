<?php

namespace App\Filament\Donor\Pages\Auth;

use App\Filament\Auth\Login as AppLogin;

/**
 * The donor panel's sign-in screen.
 *
 * Carries the full R1.6/R1.7 device-trust and contact-verification challenge
 * flow from the shared base, unchanged. Donors are held to the same login
 * requirements as staff and admins; only the audience label differs.
 */
class Login extends AppLogin
{
    protected function getAudienceSubheading(): ?string
    {
        return 'Donor';
    }
}
