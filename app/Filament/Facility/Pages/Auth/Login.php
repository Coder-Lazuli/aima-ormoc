<?php

namespace App\Filament\Facility\Pages\Auth;

use App\Filament\Auth\Login as AppLogin;

class Login extends AppLogin
{
    protected function getAudienceSubheading(): ?string
    {
        return 'Blood Service Facility Staff';
    }
}
