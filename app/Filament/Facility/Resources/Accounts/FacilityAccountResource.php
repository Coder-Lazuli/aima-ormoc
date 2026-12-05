<?php

namespace App\Filament\Facility\Resources\Accounts;

use App\Filament\Concerns\HasPersonsNavigation;
use App\Filament\Facility\Resources\Accounts\Pages\ListFacilityAccounts;
use App\Filament\Facility\Resources\Accounts\Pages\ViewFacilityAccount;
use App\Filament\Resources\Users\Accounts\AccountInfolist;
use App\Filament\Resources\Users\Accounts\AccountTable;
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

/**
 * R1.18: the facility's Accounts list and details page, the same pieces as the admin panel's
 * (AccountTable, AccountInfolist, AccountActions) over the people this actor reaches.
 *
 * People are not owned by a facility, so tenancy is off and the list is limited by
 * ManageableAccounts::scopeTo(); the details page re-checks canView() for the one record.
 * What may be done to each person is decided action by action by the same service.
 */
class FacilityAccountResource extends Resource
{
    use HasPersonsNavigation;

    protected static ?string $model = Profile::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'persons';

    protected static ?string $navigationLabel = 'Users';

    protected static ?string $modelLabel = 'user';

    protected static ?string $pluralModelLabel = 'users';

    protected static ?string $recordTitleAttribute = 'full_name';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static UnitEnum|string|null $navigationGroup = 'Users';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null && app(ManageableAccounts::class)->hasAccountsPage($actor);
    }

    public static function canView(Model $record): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null && app(ManageableAccounts::class)->canViewProfile($actor, $record);
    }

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
            'index' => ListFacilityAccounts::route('/'),
            'view' => ViewFacilityAccount::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        // A user is a person who holds an account; ManageableAccounts decides whom the actor reaches. A donor
        // with no account is reached from the Donors group (No account), not here.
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
            : app(ManageableAccounts::class)->scopeProfilesTo($query, $actor)->whereHas('users');
    }

    public static function canCreate(): bool
    {
        return false;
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
