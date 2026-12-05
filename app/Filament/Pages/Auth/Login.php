<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Auth\Login as AppLogin;

class Login extends AppLogin
{
    protected function getAudienceSubheading(): ?string
    {
        return 'App Admin';
    }
}
