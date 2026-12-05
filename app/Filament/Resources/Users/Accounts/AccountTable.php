<?php

namespace App\Filament\Resources\Users\Accounts;

use App\Filament\FacilityMark;
use App\Models\BsfVerified;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Support\AccountPresenter;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * R1.18: the list of people, a scannable summary. A row is a person (a profile) with the
 * account they hold. Per-access actions (suspend,
 * reactivate, add access, role change) live on the details page, where the
 * context for them is.
 */
class AccountTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('avatar_url')
                    ->label('')
                    ->circular()
                    ->imageSize(40),

                TextColumn::make('full_name')
                    ->label('Full name')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('middle_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('suffix', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction) => $query
                        ->orderBy('last_name', $direction)
                        ->orderBy('first_name', $direction)),

                // On All Staff the facility takes the contact's place: who works where is what that tab is for.
                TextColumn::make('facility')
                    ->label('Facility')
                    ->placeholder('—')
                    ->state(fn (Profile $record): ?string => $record->user?->bsfStaffAccount?->bsfVerified?->display_name)
                    ->formatStateUsing(FacilityMark::cell(fn (Profile $record) => $record->user?->bsfStaffAccount?->bsfVerified))
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->orWhereHas('user.bsfStaffAccount.bsfVerified', fn (Builder $q) => $q->where('display_name', 'like', "%{$search}%")))
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) === 'all_staff'),

                TextColumn::make('contact')
                    ->label('Contact')
                    ->placeholder('—')
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) !== 'all_staff')
                    // The first contact, then a small "+n" badge when the person claims more.
                    ->html()
                    ->state(function (Profile $record): ?HtmlString {
                        $user = $record->user;
                        $label = $user === null ? null : AccountPresenter::contactLabel($user);

                        if ($label === null) {
                            return null;
                        }

                        $more = AccountPresenter::moreContacts($user);

                        return new HtmlString(e($label).($more > 0
                            ? ' '.Blade::render('<x-filament::badge size="xs" color="info" title="{{ $title }}">+{{ $more }}</x-filament::badge>', ['more' => $more, 'title' => $more.' more '.($more === 1 ? 'contact' : 'contacts')])
                            : ''));
                    })
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->orWhereHas('user.contacts', fn (Builder $q) => $q->where('contact', 'like', "%{$search}%"))),

                TextColumn::make('access')
                    ->label('Access')
                    ->placeholder('—')
                    ->badge()
                    ->state(fn (Profile $record): array => $record->user === null ? [] : AccountPresenter::accessBadges($record->user))
                    ->color(fn (string $state): string => AccountPresenter::accessColor($state)),

                TextColumn::make('state')
                    ->label('State')
                    ->badge()
                    ->state(fn (Profile $record): string => AccountPresenter::personState($record))
                    ->color(fn (string $state): string => AccountPresenter::stateColor($state)),

                // When the account was registered, so the newest registrations come first.
                TextColumn::make('created_at')
                    ->label('Registered')
                    ->state(fn (Profile $record) => $record->user?->created_at)
                    ->day()
                    ->sortable(query: fn (Builder $query, string $direction) => $query
                        ->orderBy(User::select('created_at')->whereColumn('users.profile_id', 'profiles.id'), $direction)),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                // Both lists are fixed arrays, so opening a dropdown asks the server for nothing.
                Filter::make('access')
                    ->schema([
                        Select::make('access')
                            ->label('Has access')
                            ->options([
                                'app_admin' => 'App Administrator',
                                'bsf_staff' => 'BSF Staff / Admin',
                                'donor' => 'Donor',
                            ])
                            ->dynamicOptions(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['access'] ?? null,
                        fn (Builder $query, string $kind): Builder => match ($kind) {
                            'app_admin' => $query->whereHas('user.appAdminAccount'),
                            'bsf_staff' => $query->whereHas('user.bsfStaffAccount'),
                            'donor' => $query->whereHas('user.donorAccount'),
                            default => $query,
                        },
                    ))
                    ->indicateUsing(fn (array $data): ?string => filled($data['access'] ?? null) ? 'Has access: '.['app_admin' => 'App Administrator', 'bsf_staff' => 'BSF Staff / Admin', 'donor' => 'Donor'][$data['access']] : null),

                Filter::make('facility')
                    // Every facility's name: for the admin panel only.
                    ->visible(fn (): bool => app(GrantableAccess::class)->isActiveAppAdmin(Filament::auth()->user()))
                    ->schema([
                        Select::make('facility')
                            ->label('Facility')
                            ->options(BsfVerified::query()->orderBy('display_name')->pluck('display_name', 'id')->all())
                            ->searchable()
                            ->dynamicOptions(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['facility'] ?? null,
                        fn (Builder $query, string $facility): Builder => $query->whereHas('user.bsfStaffAccount', fn (Builder $q) => $q->where('bsf_verified_id', $facility)),
                    ))
                    ->indicateUsing(fn (array $data): ?string => filled($data['facility'] ?? null) ? 'Facility: '.BsfVerified::query()->whereKey($data['facility'])->value('display_name') : null),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    AccountActions::sendLink(),
                ]),
            ]);
    }
}
