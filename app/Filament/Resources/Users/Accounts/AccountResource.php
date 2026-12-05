<?php

namespace App\Filament\Resources\Users\Accounts;

use App\Filament\Concerns\HasPersonsNavigation;
use App\Filament\Resources\Users\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Models\Profile;
use App\Services\Access\ManageableAccounts;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AccountResource extends Resource
{
    use HasPersonsNavigation;

    protected static ?string $model = Profile::class;

    protected static ?string $slug = 'users/persons';

    protected static ?string $navigationLabel = 'Users';

    protected static ?string $modelLabel = 'user';

    protected static ?string $pluralModelLabel = 'users';

    protected static ?string $recordTitleAttribute = 'full_name';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static UnitEnum|string|null $navigationGroup = 'Users';

    protected static ?int $navigationSort = 1;

    public static function table(Table $table): Table
    {
        return AccountTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AccountInfolist::configurePersonCard($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccounts::route('/'),
            'create' => CreateAccount::route('/create'),
            'view' => ViewAccount::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        // A person is a profile; an app admin reaches the ones who hold an account.
        $query = parent::getEloquentQuery()
            ->with([
                'user.contacts',
                'user.appAdminAccount',
                'user.bsfStaffAccount.bsfVerified',
                'user.donorAccount',
            ]);

        $actor = Filament::auth()->user();

        return $actor === null
            ? $query->whereRaw('1 = 0')
            : app(ManageableAccounts::class)->scopeProfilesTo($query, $actor);
    }

    public static function canCreate(): bool
    {
        return CreateAccount::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canGloballySearch(): bool
    {
        return false;
    }
}
