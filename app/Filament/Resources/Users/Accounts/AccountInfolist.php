<?php

namespace App\Filament\Resources\Users\Accounts;

use App\Enums\BsfStaffRole;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\Contact;
use App\Models\Profile;
use Filament\Actions\ActionGroup;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * R1.18: the details page. The Access section lists each access with its state
 * and, beside it, the actions for that one access.
 */
class AccountInfolist
{
    public static function configurePersonCard(Schema $schema): Schema
    {
        $details = collect(self::detailEntries())
            ->sortBy(fn (TextEntry $entry): bool => $entry->getName() === 'address')
            ->values()
            ->all();

        foreach ($details as $entry) {
            $entry
                ->icon(match ($entry->getName()) {
                    'sex' => Heroicon::OutlinedUser,
                    'birthdate' => Heroicon::OutlinedCalendarDays,
                    'address' => Heroicon::OutlinedMapPin,
                    'verified_at' => Heroicon::OutlinedShieldCheck,
                    'created_at' => Heroicon::OutlinedUserPlus,
                    default => Heroicon::OutlinedNoSymbol,
                })
                ->iconColor('gray')
                ->weight(FontWeight::SemiBold);
        }

        return $schema->components([
            View::make('filament.accounts.person-card')
                ->columnSpanFull()
                ->childComponents([
                    TextEntry::make('age')
                        ->label('Age')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Profile $record): string => filled($record->birthdate)
                            ? Carbon::parse($record->birthdate)->age.' years'
                            : 'Not provided'),
                    TextEntry::make('member_since')
                        ->label('Member since')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Profile $record): ?string => $record->user?->created_at?->format('M j, Y'))
                        ->placeholder('No account'),
                    TextEntry::make('verified')
                        ->label('Verified')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Profile $record): ?string => $record->user?->verified_at?->format('M j, Y'))
                        ->placeholder('Not verified'),
                ], 'summary')
                ->schema([
                    Tabs::make('Person information')
                        ->key('personTabs', isInheritable: false)
                        ->contained(false)
                        ->persistTab(true)
                        ->extraAttributes(['class' => '[&>.fi-tabs]:mx-0! [&>.fi-tabs]:w-fit [&>.fi-tabs]:border-0 [&>.fi-tabs]:ring-0! [&>.fi-tabs]:shadow-none [&>.fi-tabs]:bg-transparent! [&>.fi-tabs]:p-0! [&>.fi-sc-tabs-tab]:border-t [&>.fi-sc-tabs-tab]:border-gray-200 [&>.fi-sc-tabs-tab]:pt-5 dark:[&>.fi-sc-tabs-tab]:border-white/10'])
                        ->tabs([
                            Tab::make('Details')
                                ->icon(Heroicon::OutlinedIdentification)
                                ->schema([
                                    Section::make('Details')
                                        ->description('Personal information and account details.')
                                        ->contained(false)
                                        ->columns(['default' => 1, 'sm' => 2])
                                        ->schema($details),
                                ]),
                            Tab::make('Contacts')
                                ->icon(Heroicon::OutlinedEnvelope)
                                ->schema([self::contactsSection()->contained(false)]),
                            Tab::make('Access')
                                ->icon(Heroicon::OutlinedKey)
                                ->schema([self::accessSection()->contained(false)]),
                        ]),
                ]),
        ]);
    }

    /** @return list<TextEntry> */
    private static function detailEntries(): array
    {
        return [
            TextEntry::make('sex')
                ->label('Sex')
                ->formatStateUsing(fn ($state): string => ucfirst(strtolower($state instanceof \BackedEnum ? $state->value : (string) $state)))
                ->placeholder('—'),

            TextEntry::make('birthdate')
                ->label('Birthdate')
                ->state(fn (Profile $record): ?string => $record->birthdate !== null
                    ? Carbon::parse($record->birthdate)->format('j M Y').' ('.Carbon::parse($record->birthdate)->age.' years)'
                    : null)
                ->placeholder('—'),

            TextEntry::make('block_requested_at')
                ->label('Blocked at')
                ->visible(fn (Profile $record): bool => $record->block_status === ProfileBlockStatus::Blocked),

            TextEntry::make('blocked_by_name')
                ->label('Blocked by')
                ->placeholder('—')
                ->state(fn (Profile $record): ?string => $record->blockedBy?->user?->name)
                ->visible(fn (Profile $record): bool => $record->block_status === ProfileBlockStatus::Blocked),

            TextEntry::make('verified_at')
                ->label('Verified at')
                ->visible(fn (Profile $record): bool => $record->user !== null)
                ->state(fn (Profile $record) => $record->user?->verified_at)
                ->placeholder('Not verified'),

            TextEntry::make('created_at')
                ->label('Registered')
                ->visible(fn (Profile $record): bool => $record->user !== null)
                ->state(fn (Profile $record) => $record->user?->created_at),

            TextEntry::make('address')
                ->label('Address')
                ->state(fn (Profile $record): string => collect([$record->barangay?->name, $record->barangay?->cityMunicipality?->name, $record->barangay?->cityMunicipality?->province?->name])->filter()->implode(', '))
                ->placeholder('—')
                ->columnSpanFull(),

        ];
    }

    private static function contactsSection(): Section
    {
        return Section::make('Contacts')
            ->key('contacts')
            ->description(fn (Profile $record): string => 'Manage contact information for communication and account security.')
            ->visible(fn (Profile $record): bool => $record->user !== null)
            ->afterHeader([
                AccountActions::addContact()->color('gray')->size('sm'),
            ])
            ->schema([
                RepeatableEntry::make('contact_rows')
                    ->hiddenLabel()
                    ->placeholder('No contacts')
                    // Best way to reach first: a verified number, a verified email, then the unverified ones.
                    ->state(fn (Profile $record): array => $record->user?->contacts->sortBy(fn (Contact $contact): int => $contact->reachPriority())->keyBy('id')->all() ?? [])
                    ->contained(false)
                    ->schema([
                        View::make('filament.accounts.contact-row')
                            ->schema([
                                TextEntry::make('contact')
                                    ->label(fn (Contact $record): ?string => $record->kind?->getLabel())
                                    ->icon(fn (Contact $record) => $record->kind?->getIcon())
                                    ->weight(FontWeight::SemiBold),
                            ])
                            ->childComponents([
                                Actions::make(fn (Contact $record): array => [
                                    ActionGroup::make([
                                        AccountActions::verifyContact($record->id),
                                        AccountActions::replaceContact($record->id),
                                        AccountActions::revokeContact($record->id)->color('danger'),
                                    ])
                                        ->record(fn ($livewire) => $livewire->getRecord()->user)
                                        ->label('Actions for '.$record->contact)
                                        ->icon(Heroicon::EllipsisVertical)
                                        ->iconButton()
                                        ->color('gray'),
                                ])->key('contactActions'),
                            ], 'actions'),
                    ]),
            ]);
    }

    private static function accessSection(): Section
    {
        return Section::make('Access')
            ->visible(fn (Profile $record): bool => $record->user !== null)
            ->description('Each access is suspended and reactivated on its own; the others stay as they are.')
            ->schema([
                TextEntry::make('app_admin_access')
                    ->label('App Administrator')
                    ->badge()
                    ->state(fn (Profile $record): string => $record->user?->appAdminAccount?->suspended ? 'Suspended' : 'Active')
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'danger')
                    ->visible(fn (Profile $record): bool => $record->user?->appAdminAccount !== null)
                    ->suffixActions([AccountActions::suspendAdminAccess(), AccountActions::reactivateAdminAccess()]),

                TextEntry::make('staff_access')
                    ->label(fn (Profile $record): string => $record->user?->bsfStaffAccount?->role === BsfStaffRole::Administrator->value ? 'BSF Admin' : 'BSF Staff')
                    ->badge()
                    ->state(fn (Profile $record): string => ($record->user?->bsfStaffAccount?->suspended ? 'Suspended' : 'Active').' · '.($record->user?->bsfStaffAccount?->bsfVerified?->display_name ?? 'facility'))
                    ->color(fn (string $state): string => str_starts_with($state, 'Active') ? 'success' : 'danger')
                    ->visible(fn (Profile $record): bool => $record->user?->bsfStaffAccount !== null)
                    ->suffixActions([AccountActions::changeStaffRole(), AccountActions::suspendStaffAccess(), AccountActions::reactivateStaffAccess()]),

                TextEntry::make('donor_access')
                    ->label('Donor')
                    ->badge()
                    ->state(function (Profile $record): string {
                        $status = $record->user?->donorAccount?->active_status;

                        return ($status instanceof DonorAccountStatus ? $status : DonorAccountStatus::tryFrom((string) $status))?->getLabel() ?? '—';
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Active' => 'success',
                        'Deactivated' => 'gray',
                        default => 'danger',
                    })
                    ->visible(fn (Profile $record): bool => $record->user?->donorAccount !== null)
                    ->suffixActions([AccountActions::suspendDonorAccess(), AccountActions::reactivateDonorAccess()]),
            ]);
    }
}
