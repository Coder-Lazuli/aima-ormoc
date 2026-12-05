<?php

namespace App\Filament\Resources\Users\Accounts\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\RegistersUsers;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Services\Access\GrantableAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * R1.16: the admin panel's entry point for creating a user. The flow is shared
 * with the facility panel (RegistersUsers).
 */
class CreateAccount extends Page
{
    use HasGroupedBreadcrumbs;
    use RegistersUsers;

    protected static string $resource = AccountResource::class;

    protected string $view = 'filament.registration.wizard';

    protected static ?string $title = 'Add user';

    protected static ?string $slug = 'create';

    public static function canAccess(array $parameters = []): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null && app(GrantableAccess::class)->canGrantAnything($actor);
    }

    public function doneUrl(): string
    {
        return ListAccounts::getUrl();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to accounts')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(ListAccounts::getUrl()),
        ];
    }
}
