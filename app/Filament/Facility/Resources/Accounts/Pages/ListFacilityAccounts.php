<?php

namespace App\Filament\Facility\Resources\Accounts\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Concerns\ShowsAccountTabs;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListFacilityAccounts extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;
    use ShowsAccountTabs;

    protected static string $resource = FacilityAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('register')
                ->label('Register account')
                ->icon(Heroicon::OutlinedUserPlus)
                ->visible(fn (): bool => RegisterAccount::canAccess())
                ->url(fn (): string => RegisterAccount::getUrl()),
        ];
    }
}
