<?php

namespace App\Filament\Facility\Resources\Donors\Pages;

use App\Actions\ManageDonorContactsAction;
use App\Enums\ContactKind;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ManagesAccountPage;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\StartAttemptAction;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Resources\Users\Accounts\AccountActions;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\Profile;
use App\Services\Access\ManageableAccounts;
use App\Support\AddressLabel;
use App\Support\DonorAvailability;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A donor's page: R8.1's landing place for a scanned donor code with no attempt in progress, and
 * where a donor from the directory is worked from. It shows the facts a counter clerk needs
 * (eligibility, the donor, their contacts) and the few actions that belong to the donor as a
 * person: start an attempt, edit the profile, register an account, block the profile. Account
 * administration stays on the Users page. R4.3's self-service reads remain unbuilt and, per
 * that requirement's own TAC, are not Filament resources.
 */
class ViewDonor extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    // The contact forms (add, verify, replace) keep their working state on the page, as on the Users page.
    use ManagesAccountPage;

    protected static string $resource = DonorResource::class;

    protected static ?string $title = 'Donor';

    /**
     * R4.1, R4.4, R2.2: where an attempt is started, the profile corrected, an account registered
     * for a donor with none, and the profile blocked. The last three are the Users page's own
     * actions (AccountActions), pointed at this donor's profile, so who may do each, and when it is
     * offered, is decided in one place. Contacts are handled on their own later.
     *
     * @return array<Action | ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        $profile = fn (): Profile => $this->getRecord()->profile;

        return [
            StartAttemptAction::make('startAttempt'),
            // The way back to the person: a donor with an account goes to their user details page, one with none is offered
            // Register account instead (the Users page's button to the donor page is its mirror).
            Action::make('userPage')
                ->label('User page')
                ->icon(Heroicon::OutlinedUserCircle)
                ->color('gray')
                ->visible(fn (): bool => $this->getRecord()->user !== null
                    && FacilityAccountResource::canView($profile()))
                ->url(fn (): string => FacilityAccountResource::getUrl('view', ['record' => $profile()])),
            AccountActions::registerAccount(RegisterAccount::class)->record($profile)->color('primary'),
            // A blocked donor's page is read-only: the administrators who may lift the block get this alone.
            AccountActions::unblockProfile()->record($profile)->after(fn () => $this->afterProfileChange()),
            ActionGroup::make([
                AccountActions::editProfile()->record($profile)->after(fn () => $this->afterProfileChange()),
                // A blocked donor leaves the directory, so staff are taken back to it.
                AccountActions::blockProfile()->record($profile)->after(function (): void {
                    if ($this->getRecord()->profile()->value('block_status') === ProfileBlockStatus::Blocked) {
                        $this->redirect(DonorResource::getUrl('index'));
                    }
                }),
            ])
                ->label('More')
                ->color('gray'),
        ];
    }

    /**
     * The Users page's contact actions (add, verify, replace, revoke), pointed at this donor's user
     * account, so who may do each, and when it is offered, is decided in one place. Revoke is an app
     * administrator's and so is never offered to a facility actor.
     *
     * @return list<Action>
     */
    private function contactActions(?int $contactId = null): array
    {
        $user = fn () => $this->getRecord()->user;

        return array_map(
            fn (Action $action): Action => $action->record($user)->after(fn () => $this->afterProfileChange()),
            $contactId === null
            ? [AccountActions::addContact()->label('Add contact')->color('gray')->size('sm')]
            : [AccountActions::verifyContact($contactId), AccountActions::replaceContact($contactId), AccountActions::revokeContact($contactId)],
        );
    }

    /**
     * R4.5: add a contact the donor claimed, for the administrators of a blood bank only. A donor
     * holds at most one email and one phone number, so Add offers only the kinds not held, and is disabled
     * once both are. The writes are ManageDonorContactsAction's.
     *
     * @return list<Action>
     */
    private function donorContactActions(): array
    {
        $allowed = fn (Donor $record): bool => $record->user === null
            && $record->profile?->block_status !== ProfileBlockStatus::Blocked
            && app(ManageableAccounts::class)->isBloodBankAdministrator(Filament::auth()->user());
        $held = fn (Donor $record, ContactKind $kind): bool => $record->claimedDonorContacts()->contains(fn (Contact $contact): bool => $contact->kind === $kind);

        return [
            Action::make('addDonorContact')
                ->label('Add contact')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->size('sm')
                ->color('gray')
                ->modalWidth('md')
                ->modalDescription('A donor has at most one email and one phone number. Neither is verified: the donor proves ownership if they register an account.')
                ->visible(fn (Donor $record): bool => $allowed($record))
                ->disabled(fn (Donor $record): bool => $held($record, ContactKind::PhoneNumber) && $held($record, ContactKind::Email))
                ->tooltip(fn (Donor $record): ?string => $held($record, ContactKind::PhoneNumber) && $held($record, ContactKind::Email)
                    ? 'Email and phone are both on record.'
                    : null)
                ->schema(fn (Donor $record): array => [
                    TextInput::make('phone')
                        ->label('Phone number')
                        ->tel()
                        ->placeholder('09XX XXX XXXX')
                        ->requiredWithout('email')
                        ->visible(! $held($record, ContactKind::PhoneNumber)),
                    TextInput::make('email')
                        ->label('Email')
                        ->email()
                        ->requiredWithout('phone')
                        ->visible(! $held($record, ContactKind::Email)),
                ])
                ->action(function (Donor $record, array $data): void {
                    try {
                        app(ManageDonorContactsAction::class)->add($record, $data, Filament::auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->warning()->title('Contact not added')->body((string) collect($exception->errors())->flatten()->first())->send();

                        return;
                    }

                    Notification::make()->success()->title('Contact added')->send();
                })
                ->after(fn () => $this->afterProfileChange()),

        ];
    }

    private function removeDonorContactAction(): Action
    {
        return Action::make('removeDonorContact')
            ->label('Remove contact')
            ->icon(Heroicon::OutlinedTrash)
            ->iconButton()
            ->color('danger')
            ->tooltip('Remove contact')
            ->requiresConfirmation()
            ->modalWidth('md')
            ->modalHeading('Remove contact?')
            ->modalDescription(fn (Contact $record): string => 'Remove '.$record->contact.' from this donor’s record? If it was their only contact, they are asked for another at their next visit.')
            ->modalSubmitActionLabel('Remove')
            ->visible(fn (): bool => $this->getRecord()->user === null
                && $this->getRecord()->profile?->block_status !== ProfileBlockStatus::Blocked
                && app(ManageableAccounts::class)->isBloodBankAdministrator(Filament::auth()->user()))
            ->action(function (Contact $record): void {
                try {
                    app(ManageDonorContactsAction::class)->remove($this->getRecord(), $record, Filament::auth()->user());
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('Contact not removed')->body((string) collect($exception->errors())->flatten()->first())->send();

                    return;
                }

                Notification::make()->success()->title('Contact removed')->send();
            })
            ->after(fn () => $this->afterProfileChange());
    }

    /** What the page shows was read before the change; read it again. */
    private function afterProfileChange(): void
    {
        $this->record = Donor::query()->findOrFail($this->getRecord()->getKey());
        $this->cacheSchema('infolist');
    }

    public function infolist(Schema $schema): Schema
    {
        $record = $this->getRecord()->loadMissing([
            'profile.barangay.cityMunicipality.province',
            'user.contacts',
            'user.donorAccount',
            'claimedContacts.contact',
        ]);

        // Read once: eligibility() asks the database, and three entries below use it.
        $standing = $record->eligibility();
        $viewerBankId = Filament::getTenant()?->getKey();
        // B75: an attempt at another blood bank is never named, nor linked: only "Not available".
        $attemptHere = $standing['open_attempt'] !== null && (int) $standing['open_attempt']->blood_bank_id === (int) $viewerBankId;
        $availability = DonorAvailability::of($record, $viewerBankId, $standing['open_attempt'] !== null, $attemptHere, $standing['last_donated_at']);

        return $schema
            ->record($record)
            ->components([
                View::make('filament.facility.donor-card')
                    ->columnSpanFull()
                    ->childComponents([
                        TextEntry::make('bloodGroup')
                            ->label('Blood type')
                            ->badge()
                            ->color('gray')
                            ->state(fn (Donor $record): ?string => $record->bloodGroup())
                            ->placeholder('Not recorded'),
                        TextEntry::make('availability')
                            ->label('Availability')
                            ->badge()
                            ->state($availability->state)
                            ->color(DonorAvailability::colorFor($availability->state))
                            ->helperText($availability->note),
                        TextEntry::make('lastDonation')
                            ->label('Last donation')
                            ->weight(FontWeight::SemiBold)
                            ->state($standing['last_donated_at']?->format('M j, Y'))
                            ->placeholder('None on record'),
                        TextEntry::make('attemptInProgress')
                            ->label('Attempt in progress')
                            ->state('At this facility. Open it.')
                            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                            ->color('primary')
                            ->url(fn (): string => DonationAttemptResource::getUrl('view', ['record' => $standing['open_attempt']]))
                            ->visible($attemptHere)
                            ->columnSpanFull(),
                    ], 'summary')
                    ->schema([
                        Tabs::make('Donor information')
                            ->key('donorTabs', isInheritable: false)
                            ->contained(false)
                            ->persistTab(true)
                            ->extraAttributes(['class' => '[&>.fi-tabs]:mx-0! [&>.fi-tabs]:w-fit [&>.fi-tabs]:border-0 [&>.fi-tabs]:ring-0! [&>.fi-tabs]:shadow-none [&>.fi-tabs]:bg-transparent! [&>.fi-tabs]:p-0! [&>.fi-sc-tabs-tab]:border-t [&>.fi-sc-tabs-tab]:border-gray-200 [&>.fi-sc-tabs-tab]:pt-5 dark:[&>.fi-sc-tabs-tab]:border-white/10'])
                            ->tabs([
                                Tab::make('Details')
                                    ->icon(Heroicon::OutlinedIdentification)
                                    ->schema([
                                        Section::make('Personal details')
                                            ->contained(false)
                                            ->columns(1)
                                            ->schema([
                                                TextEntry::make('sex')
                                                    ->label('Sex')
                                                    ->icon(Heroicon::OutlinedUser)
                                                    ->iconColor('gray')
                                                    ->weight(FontWeight::SemiBold)
                                                    ->state(fn (Donor $record): ?string => filled($record->profile?->sex) ? ucfirst(strtolower($record->profile->sex instanceof \BackedEnum ? $record->profile->sex->value : (string) $record->profile->sex)) : null)
                                                    ->placeholder('—'),
                                                TextEntry::make('birthdate')
                                                    ->label('Birthdate')
                                                    ->icon(Heroicon::OutlinedCalendarDays)
                                                    ->iconColor('gray')
                                                    ->weight(FontWeight::SemiBold)
                                                    ->state(fn (Donor $record): ?string => $record->profile?->birthdate !== null
                                                        ? Carbon::parse($record->profile->birthdate)->format('M j, Y').' ('.Carbon::parse($record->profile->birthdate)->age.' years)'
                                                        : null)
                                                    ->placeholder('—'),
                                                TextEntry::make('blockedAt')
                                                    ->label('Blocked at')
                                                    ->state(fn (Donor $record) => $record->profile?->block_requested_at)
                                                    ->placeholder('—')
                                                    ->visible(fn (Donor $record): bool => $record->profile?->block_status === ProfileBlockStatus::Blocked),
                                                TextEntry::make('address')
                                                    ->label('Address')
                                                    ->icon(Heroicon::OutlinedMapPin)
                                                    ->iconColor('gray')
                                                    ->weight(FontWeight::SemiBold)
                                                    ->state(fn (Donor $record): ?string => $record->profile?->barangay_id !== null ? AddressLabel::forBarangay($record->profile->barangay_id) : null)
                                                    ->placeholder('—')
                                                    ->columnSpanFull(),
                                            ]),

                                    ]),
                                Tab::make('Contacts')
                                    ->icon(Heroicon::OutlinedEnvelope)
                                    ->schema([
                                        // A donor with an account has the user's contacts only; one without has the donor's only (R4.5).
                                        Section::make('User contacts')
                                            ->key('userContacts')
                                            ->contained(false)
                                            ->description('The contacts on the donor\'s user account.')
                                            ->visible(fn (Donor $record): bool => $record->user !== null)
                                            ->afterHeader($this->contactActions())
                                            ->schema([
                                                TextEntry::make('accountState')
                                                    ->label('User account')
                                                    ->badge()
                                                    ->state(fn (Donor $record): DonorAccountStatus|string => $record->user?->donorAccount?->active_status ?? 'No user account')
                                                    ->color(fn (mixed $state): string => $state instanceof DonorAccountStatus ? $state->getColor() : 'gray'),
                                                RepeatableEntry::make('accountContactRows')
                                                    ->hiddenLabel()
                                                    ->contained(false)
                                                    ->placeholder('No contacts')
                                                    ->state(fn (Donor $record): array => $record->accountContacts()->keyBy('id')->all())
                                                    ->schema([
                                                        View::make('filament.accounts.contact-row')
                                                            ->schema([
                                                                TextEntry::make('contact')
                                                                    ->label(fn (Contact $record): string => $record->kind->getLabel())
                                                                    ->icon(fn (Contact $record): Heroicon => $record->kind->getIcon())
                                                                    ->weight(FontWeight::SemiBold),
                                                            ])
                                                            ->childComponents([
                                                                Actions::make(fn (Contact $record): array => [
                                                                    ActionGroup::make($this->contactActions($record->id))
                                                                        ->label('Actions for '.$record->contact)
                                                                        ->icon(Heroicon::EllipsisVertical)
                                                                        ->iconButton()
                                                                        ->color('gray'),
                                                                ])->key('contactActions'),
                                                            ], 'actions'),
                                                    ]),
                                            ]),

                                        Section::make('Donor contacts')
                                            ->key('donorContacts')
                                            ->contained(false)
                                            ->description('The contacts the donor claimed before having a user account.')
                                            ->visible(fn (Donor $record): bool => $record->user === null)
                                            ->afterHeader($this->donorContactActions())
                                            ->schema([
                                                RepeatableEntry::make('donorContactRows')
                                                    ->hiddenLabel()
                                                    ->contained(false)
                                                    ->placeholder('None')
                                                    ->state(fn (Donor $record): array => $record->claimedDonorContacts()->keyBy('id')->all())
                                                    ->schema([
                                                        View::make('filament.accounts.contact-row')
                                                            ->schema([
                                                                TextEntry::make('contact')
                                                                    ->label(fn (Contact $record): string => $record->kind->getLabel())
                                                                    ->icon(fn (Contact $record): Heroicon => $record->kind->getIcon())
                                                                    ->weight(FontWeight::SemiBold),
                                                            ])
                                                            ->childComponents([
                                                                Actions::make([$this->removeDonorContactAction()])
                                                                    ->key('contactActions'),
                                                            ], 'actions'),
                                                    ]),
                                            ]),
                                    ]),
                            ]),
                    ]),
            ]);
    }
}
