<?php

namespace App\Filament\Donor\Pages\DonorProfile;

use App\Filament\Donor\Pages\AccountContacts;
use Filament\Pages\Page;

class LocationConsent extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    public function mount(): void
    {
        $this->redirect(AccountContacts::getUrl(panel: 'donor'));
    }
}
