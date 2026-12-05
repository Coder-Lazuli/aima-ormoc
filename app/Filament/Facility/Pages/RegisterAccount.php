<?php

namespace App\Filament\Facility\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\RegistersUsers;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Services\Access\GrantableAccess;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * R1.16: the facility panel's way to register a user. The flow is shared with the
 * admin panel's Add User (RegistersUsers). A facility administrator gets the full
 * wizard for their own facility; plain staff get the shorter one that only gives
 * Donor access to an existing donor.
 */
class RegisterAccount extends Page
{
    use HasGroupedBreadcrumbs;
    use RegistersUsers;

    protected string $view = 'filament.registration.wizard';

    protected static ?string $title = 'Register account';

    // Reached from the Register account button on the Accounts list, not from the sidebar.
    protected static bool $shouldRegisterNavigation = false;

    /** @return array<string, string> */
    protected function parentBreadcrumbs(): array
    {
        return [FacilityAccountResource::getUrl() => 'Users'];
    }

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null && app(GrantableAccess::class)->canGrantAnything($actor);
    }

    public function doneUrl(): string
    {
        return Filament::getUrl();
    }
}
