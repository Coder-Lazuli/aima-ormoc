<?php

namespace App\Filament\Facility\Resources\BlockedDonors;

use App\Actions\UnblockProfileAction;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\BlockedDonors\Pages\ListBlockedDonors;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Models\Donor;
use App\Services\Access\ManageableAccounts;
use App\Support\ActorRole;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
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
 * R2.2, R4.4: the donors whose profile is blocked, for the blood bank administrators who may lift the
 * block. A blocked donor withdrew consent to processing, so they are in no other list; this is where an
 * administrator finds them to identify them and unblock. Same shape as No account: only what tells
 * the person apart, read-only, and a row opens the donor's page (which, for a blocked donor, is read-only
 * with Unblock profile as its only action).
 */
class BlockedDonorResource extends Resource
{
    protected static ?string $model = Donor::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'blocked-donors';

    protected static ?string $navigationLabel = 'Blocked';

    protected static ?string $modelLabel = 'blocked donor';

    protected static ?string $pluralModelLabel = 'blocked donors';

    protected static UnitEnum|string|null $navigationGroup = 'Donors';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedNoSymbol;

    protected static ?int $navigationSort = 4;

    public static function canViewAny(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null
            && $actor->can('viewAny', Donor::class)
            && app(ManageableAccounts::class)->reachesBlockedDonors($actor);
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
                TextColumn::make('profile.block_requested_at')
                    ->label('Blocked at')
                    ->day()
                    ->placeholder('—')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('profiles.block_requested_at', $direction)),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('profiles.block_requested_at')->orderBy('donors.id'))
            ->recordActions([
                // R2.2, R2.3: an administrator lifts the block on the donor's re-consent. Accounts stay suspended
                // until someone reactivates them.
                Action::make('unblockProfile')
                    ->label('Unblock profile')
                    ->link()
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Unblock this profile?')
                    ->modalDescription('Processing of this person\'s details resumes. If they have an account, they are told, and each of their accesses stays suspended until someone reactivates it.')
                    ->modalSubmitActionLabel('Unblock profile')
                    ->visible(fn (Donor $record): bool => $record->profile !== null
                        && app(ManageableAccounts::class)->canLiftBlock(Filament::auth()->user(), $record->profile))
                    ->action(function (Donor $record): void {
                        $actor = Filament::auth()->user();

                        abort_unless(app(ManageableAccounts::class)->canLiftBlock($actor, $record->profile), 403);

                        app(UnblockProfileAction::class)->handle(
                            profile: $record->profile,
                            reason: 're_consent',
                            actor: $actor,
                            actorRole: ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value,
                        );

                        Notification::make()->success()->title('Profile unblocked')->send();
                    }),
            ])
            ->recordUrl(fn (Donor $record): string => ViewDonor::getUrl(['record' => $record]));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select('donors.*')
            ->join('profiles', 'profiles.id', '=', 'donors.profile_id')
            ->where('profiles.block_status', ProfileBlockStatus::Blocked->value)
            ->with('profile');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlockedDonors::route('/'),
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
