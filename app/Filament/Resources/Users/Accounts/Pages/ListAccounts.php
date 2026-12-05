<?php

namespace App\Filament\Resources\Users\Accounts\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Concerns\ShowsAccountTabs;
use App\Filament\Resources\Users\Accounts\AccountResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAccounts extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;
    use ShowsAccountTabs;

    protected static string $resource = AccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addUser')
                ->label('Add User')
                ->icon(Heroicon::OutlinedUserPlus)
                ->visible(fn (): bool => CreateAccount::canAccess())
                ->url(CreateAccount::getUrl()),
        ];
    }
}
