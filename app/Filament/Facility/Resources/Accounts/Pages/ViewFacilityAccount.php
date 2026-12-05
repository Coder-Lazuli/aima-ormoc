<?php

namespace App\Filament\Facility\Resources\Accounts\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ManagesAccountPage;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Resources\Users\Accounts\AccountActions;
use App\Models\Profile;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewFacilityAccount extends ViewRecord
{
    use HasGroupedBreadcrumbs;
    use ManagesAccountPage;

    protected static string $resource = FacilityAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // A blood bank works a donor from the donor's page: eligibility, availability, attempts.
            Action::make('donorPage')
                ->label('Donor page')
                ->icon(Heroicon::OutlinedIdentification)
                ->color('gray')
                ->visible(fn (Profile $record): bool => $record->donor !== null
                    && (Filament::auth()->user()?->can('view', $record->donor) ?? false))
                ->url(fn (Profile $record): string => ViewDonor::getUrl(['record' => $record->donor])),
            // Changing the person stays out of the way of the donor page link: everything else sits behind the menu.
            ActionGroup::make([
                AccountActions::editProfile(),
                AccountActions::registerAccount(RegisterAccount::class),
                AccountActions::addAccess(),
                AccountActions::sendLink(),
                AccountActions::unblockProfile(),
                AccountActions::blockProfile(),
            ])
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->iconButton()
                ->color('gray')
                ->tooltip('More actions'),
        ];
    }
}
