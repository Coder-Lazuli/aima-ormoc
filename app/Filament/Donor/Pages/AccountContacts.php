<?php

namespace App\Filament\Donor\Pages;

use App\Actions\ContactRemovalGuard;
use App\Enums\ContactKind;
use App\Filament\Auth\Concerns\InteractsWithAccountSections;
use App\Filament\Auth\Concerns\InteractsWithSelfBlockActions;
use App\Filament\Donor\Navigation\AccountSettingsSubNavigation;
use App\Filament\Donor\Pages\Concerns\InteractsWithDonorAccess;
use App\Filament\Donor\Pages\Concerns\InteractsWithLocationConsent;
use App\Filament\Donor\Pages\DonorProfile\Concerns\InteractsWithDonorProfileActions;
use App\Models\Contact;
use App\Services\Donors\DonorPersonalInformation;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;

/**
 * Account: recorded personal information, contacts, location sharing and
 * donor access. Security remains on the auth.profile page.
 *
 * An ordinary page (not an EditProfile descendant: EditProfile hardcodes its
 * relative route name to `profile`, so a second descendant steals the
 * profile route). Contact actions come from InteractsWithAccountSections.
 * The Security half lives on auth.profile; both pages render the
 * shared top sub-navigation so the pair reads as one destination.
 * Identity stays read-only here — R1.18 grants correction to authorized
 * staff/admins, so donors are told to ask blood-bank staff or the DPO.
 */
class AccountContacts extends Page
{
    use InteractsWithAccountSections;
    use InteractsWithDonorAccess;
    use InteractsWithDonorProfileActions;
    use InteractsWithLocationConsent;
    use InteractsWithSelfBlockActions;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'account-contacts';

    protected static ?string $title = 'Account';

    protected static ?string $navigationLabel = 'Account';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /**
     * R1.23: Add a contact, and Verify beside each of the donor's own unverified ones. Both open the page that proves
     * a contact with a code; neither changes anything here.
     *
     * @return array<string, Action>
     */
    protected function extraContactActions(): array
    {
        $actions = [];

        foreach ($this->getContacts()->whereNull('verified_at') as $contact) {
            $actions["verify-contact-{$contact->getKey()}"] = Action::make("verify-contact-{$contact->getKey()}")
                ->label("Verify {$contact->contact}")
                ->icon(Heroicon::OutlinedCheckBadge)
                ->size(Size::Small)
                ->outlined()
                ->url(AddContact::getUrl(['contact' => $contact->getKey()]));
        }

        $actions['add-contact'] = Action::make('add-contact')
            ->label('Add a contact')
            ->icon(Heroicon::OutlinedPlus)
            ->size(Size::Small)
            ->outlined()
            ->url(fn (): string => AddContact::getUrl());

        return $actions;
    }

    public function getSubNavigation(): array
    {
        return AccountSettingsSubNavigation::items();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            $this->personalInformationSection(),
            $this->getContactInformationSection(),
            $this->locationSharingSection(),
            $this->donorAccessSection(),
            $this->stopUsingDataSection(),
        ]);
    }

    private function personalInformationSection(): Section
    {
        $information = app(DonorPersonalInformation::class)->for($this->getUser());

        return Section::make('Personal information')
            ->description('To correct these recorded details, ask blood-bank staff or the DPO.')
            ->columns(2)
            ->schema([
                TextEntry::make('identity_name')
                    ->label('Full name')
                    ->state(fn (): string => $information['full_name']),
                TextEntry::make('identity_birthdate')
                    ->label('Birthdate')
                    ->day()
                    ->placeholder('—')
                    ->state(fn (): ?string => $information['birthdate']),
                TextEntry::make('identity_sex')
                    ->label('Sex')
                    ->placeholder('Not recorded')
                    ->state(fn (): ?string => $information['sex']),
                TextEntry::make('identity_address')
                    ->label('Recorded address')
                    ->placeholder('Not recorded')
                    ->state(fn (): ?string => $information['address']),
            ])->footer([
                Action::make('correctionGuidance')
                    ->label('How to request a correction?')
                    ->color('gray')
                    ->link()
                    ->url(route('terms').'#17-your-rights-and-choices')
                    ->openUrlInNewTab(),
            ]);
    }

    protected function getContactInformationSection(): Section
    {
        return Section::make('Contacts')
            ->description('Choose whether each contact gets reminders and updates. Security notices about your account always arrive, and in-app notifications stay on.')
            ->schema(function (): array {
                if ($this->getContacts()->isEmpty()) {
                    return [
                        TextEntry::make('empty_contacts')
                            ->hiddenLabel()
                            ->state('No contacts linked to your account')
                            ->belowContent('Ask blood-bank staff for help with your contacts.'),
                    ];
                }

                return $this->getContacts()->sortBy('id')->map(function (Contact $contact): Group {
                    $channel = $contact->kind === ContactKind::Email ? 'Email' : 'SMS';
                    $actions = $this->getContactActions();

                    return Group::make([
                        TextEntry::make("contact_{$contact->id}")
                            ->label($contact->kind->getLabel())
                            ->icon($contact->verified_at ? Heroicon::CheckCircle : $contact->kind->getIcon())
                            ->iconColor($contact->verified_at ? 'success' : null)
                            ->state($contact->contact)
                            ->belowContent(app(ContactRemovalGuard::class)->leavesNoVerifiedContact($contact, $this->getContacts())
                                ? 'Keep at least one verified contact. Your last verified contact cannot be removed.'
                                : null),
                        TextEntry::make("delivery_{$contact->id}")
                            ->label("{$channel} delivery")
                            ->state($contact->notify ? 'On' : 'Off')
                            ->belowContent($contact->verified_at === null
                                ? 'Verification is required before messages can be sent.'
                                : null)
                            ->suffixAction($actions["toggle-notify-{$contact->id}"]),
                        Actions::make(array_values(array_filter([
                            $actions["verify-contact-{$contact->id}"] ?? null,
                            $actions["remove-contact-{$contact->id}"],
                        ])))->columnSpanFull(),
                    ])->columns(2);
                })->all();
            })
            // R1.23: adding a contact sits under the list, so it is there whether or not the donor holds any.
            ->footer(fn (): array => [Actions::make([$this->getContactActions()['add-contact']])])
            ->visible(fn (): bool => ! $this->isForcedChange());
    }
}
