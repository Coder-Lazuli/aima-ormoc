<?php

namespace App\Filament\Facility\Resources\NoAccountDonors;

use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Facility\Resources\NoAccountDonors\Pages\ListNoAccountDonors;
use App\Models\Donor;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * R4.4: the donors a blood bank has recorded who have no user account, so staff can see who could be
 * offered one. Unlike the directory, which is for reaching donors who can give now, this is about the
 * person, and only what is needed to tell them apart: photo, name, sex, birthdate and when they were first recorded. Read-only: a row opens the
 * donor's page, where Register account and the rest of what staff can do for a donor are.
 *
 * A blocked donor is not listed (R2.2), as in the directory.
 */
class NoAccountDonorResource extends Resource
{
    protected static ?string $model = Donor::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'no-account-donors';

    protected static ?string $navigationLabel = 'No account';

    protected static ?string $modelLabel = 'donor';

    protected static ?string $pluralModelLabel = 'donors with no account';

    protected static UnitEnum|string|null $navigationGroup = 'Donors';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUserMinus;

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return DonorResource::canViewAny();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('profile.avatar_url')
                    ->label('')
                    ->circular()
                    ->imageSize(40),
                TextColumn::make('profile.full_name')
                    ->label('Name')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $match): Builder => $match
                        ->where('profiles.first_name', 'like', "%{$search}%")
                        ->orWhere('profiles.middle_name', 'like', "%{$search}%")
                        ->orWhere('profiles.last_name', 'like', "%{$search}%")
                        ->orWhere('profiles.suffix', 'like', "%{$search}%")))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy('profiles.first_name', $direction)
                        ->orderBy('profiles.last_name', $direction)),
                TextColumn::make('profile.sex')
                    ->label('Sex')
                    ->formatStateUsing(fn (mixed $state): string => ucfirst(strtolower($state instanceof \BackedEnum ? $state->value : (string) $state)))
                    ->placeholder('—'),
                TextColumn::make('profile.birthdate')
                    ->label('Birthdate')
                    ->day()
                    ->description(fn (Donor $donor): ?string => $donor->profile?->birthdate !== null
                        ? Carbon::parse($donor->profile->birthdate)->age.' years'
                        : null)
                    ->placeholder('—')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('profiles.birthdate', $direction)),
                // When the donor was first recorded at a blood bank.
                TextColumn::make('created_at')
                    ->label('Registered')
                    ->day()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('donors.created_at', $direction)),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('donors.created_at')->orderBy('donors.id'))
            ->recordActions([
                // Starts the register-account wizard with this donor already chosen; offered to whoever may register accounts.
                Action::make('registerAccount')
                    ->label('Register account')
                    ->link()
                    ->visible(fn (): bool => RegisterAccount::canAccess())
                    ->url(fn (Donor $record): string => RegisterAccount::getUrl(['profile' => $record->profile_id])),
            ])
            ->recordUrl(fn (Donor $record): string => ViewDonor::getUrl(['record' => $record]));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select('donors.*')
            ->join('profiles', 'profiles.id', '=', 'donors.profile_id')
            ->where('profiles.block_status', ProfileBlockStatus::Active->value)
            ->whereDoesntHave('user')
            ->with('profile');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNoAccountDonors::route('/'),
        ];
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
