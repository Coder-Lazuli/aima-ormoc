<?php

namespace App\Filament\Auth\Concerns;

use App\Actions\ContactRemovalGuard;
use App\Actions\RemoveContactAction;
use App\Actions\SetContactNotifyAction;
use App\Enums\ContactKind;
use App\Models\Contact;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use LogicException;

/**
 * Profile identity and contact sections shared by the self-service account
 * pages.
 *
 * Used by the shared AccountSettings base (all three panels) and by the
 * donor Account & contacts ordinary page, which cannot extend EditProfile:
 * EditProfile hardcodes its relative route name to `profile`, so a second
 * EditProfile descendant steals the profile route name and its URL resolves
 * to the wrong page. A plain Page with this trait keeps its own route while
 * rendering identical sections. Moved verbatim; behavior is unchanged.
 */
trait InteractsWithAccountSections
{
    use InteractsWithContactActions;

    /**
     * The signed-in user's claimed contacts, loaded once per request. The
     * contact TextEntry reads it from both its hint and state closures.
     *
     * @var Collection<int, Contact>|null
     */
    private ?Collection $contacts = null;

    protected function getProfileInformationSection(): Section
    {
        return Section::make()
            ->heading('Profile information')
            ->columns(2)
            ->schema([
                TextEntry::make('name')
                    ->label('Full name')
                    ->placeholder('â€”')
                    ->state(fn (): string => $this->getUser()->name),

                TextEntry::make('email')
                    ->label('Email')
                    ->placeholder('No email on file')
                    ->state(fn (): ?string => $this->getUser()->email),

                TextEntry::make('verified_at')
                    ->label('Verification')
                    ->moment()
                    ->placeholder('Not verified')
                    ->state(fn () => $this->getUser()->verified_at),
            ])
            ->visible(fn (): bool => ! $this->isForcedChange());
    }

    protected function getContactInformationSection(): Section
    {
        return Section::make()
            ->heading('Contact information')
            ->description('Email addresses and phone numbers linked to your account.')
            ->schema([
                TextEntry::make('contacts')
                    ->label(fn (): string => $this->getContactsLabel())
                    ->afterLabel(
                        function (): ?string {
                            $contacts = $this->getContacts();

                            if ($contacts->isEmpty()) {
                                return null;
                            }

                            return $contacts->every->verified_at ? 'Verified' : 'Unverified';
                        }

                    )
                    ->icon(fn (): Heroicon => $this->getContactsIcon())
                    ->listWithLineBreaks()
                    ->state(fn (): array => $this->getContacts()->pluck('contact')->all())
                    // R6.1-EX3 / R1.11: the per-contact actions have to be
                    // attached to a schema component to render at all.
                    // InteractsWithContactActions only registers them by
                    // name on the Livewire component, which makes them
                    // reachable from a test but leaves no button on the
                    // page - so without this the contacts listed here had
                    // no controls whatsoever.
                    ->afterContent(fn (): Actions => Actions::make($this->getContactActions()))
                    ->placeholder('No contacts on file'),
            ])
            ->visible(fn (): bool => ! $this->isForcedChange());
    }

    /** B92: why a contact cannot be removed (the one RemoveContactAction refuses), or null. */
    private function whyContactStays(Contact $contact): ?string
    {
        return app(ContactRemovalGuard::class)->leavesNoVerifiedContact($contact, $this->getContacts())
            ? 'This is your last verified contact.'
            : null;
    }

    protected function getRemoveContactAction(Contact $contact): Action
    {
        return Action::make("remove-contact-{$contact->getKey()}")
            ->label('Remove')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->size(Size::Small)
            ->outlined()
            ->requiresConfirmation()
            ->modalHeading('Remove this contact')
            ->modalDescription("Remove {$contact->contact} from your account? To link it again, ask authorized staff for help.")
            ->modalSubmitActionLabel('Remove')
            ->disabled(fn (): bool => $this->whyContactStays($contact) !== null)
            ->tooltip(fn (): ?string => $this->whyContactStays($contact))
            ->action(function () use ($contact): void {
                app(RemoveContactAction::class)->handle($this->getUser(), $contact);

                $this->forgetMemoizedContactActions();
                $this->contacts = null;

                Notification::make()
                    ->success()
                    ->title('Contact removed')
                    ->body('The contact is no longer linked to your account.')
                    ->send();
            });
    }

    /**
     * R6.1-EX3 - "a recipient can turn off contact-channel delivery for their
     * own contacts at any time".
     *
     * contacts.notify is the gate on contact-channel delivery of operational
     * notices (NotificationService::deliverableContacts); security notices
     * ignore it (B73). It was writeable only by the paths that claim a
     * contact, so a user who wanted no such messages had no way to say so.
     * This action is that way.
     *
     * Scoped to the signed-in user's own contacts, the only set the page loads
     * (getContacts()), so there is no ownership check to add here.
     *
     * Deliberately silent: the requirement names no audit event and no
     * notification for a recipient muting their own delivery preference, so
     * neither is invented. Turning delivery off is the whole effect.
     */
    protected function getToggleNotifyAction(Contact $contact): Action
    {
        $enabled = (bool) $contact->notify;

        return Action::make("toggle-notify-{$contact->getKey()}")
            ->label($enabled ? 'Turn off notifications' : 'Turn on notifications')
            ->icon($enabled ? Heroicon::OutlinedBellSlash : Heroicon::OutlinedBell)
            ->color($enabled ? 'gray' : 'success')
            ->size(Size::Small)
            ->outlined()
            ->action(function () use ($contact): void {
                app(SetContactNotifyAction::class)->handle($this->getUser(), $contact, ! $contact->notify);

                // Rebuild the actions so the next render labels this one from
                // the contact's new state.
                $this->forgetMemoizedContactActions();
                $this->contacts = null;

                Notification::make()
                    ->success()
                    ->title('Delivery preference saved')
                    ->body($contact->notify
                        ? ($contact->verified_at === null
                            ? "Delivery is on for {$contact->contact}. Verification is required before messages can be sent."
                            : "Delivery is on for {$contact->contact}.")
                        : "Delivery is off for {$contact->contact}. In-app notifications stay on, and security notices still arrive.")
                    ->send();
            });
    }

    public function getUser(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new LogicException('The authenticated user object must be a User to allow the account settings page to update it.');
        }

        return $user;
    }

    /**
     * @return Collection<int, Contact>
     */
    protected function getContacts(): Collection
    {
        return $this->contacts ??= $this->getUser()->contacts()->get();
    }

    protected function isForcedChange(): bool
    {
        return (bool) $this->getUser()->require_pw_change;
    }

    /**
     * @return SupportCollection<int, ContactKind>
     */
    private function getContactKinds(): SupportCollection
    {
        return $this->getContacts()->pluck('kind')->unique();
    }

    private function getContactsLabel(): string
    {
        $kinds = $this->getContactKinds();

        return ($kinds->count() === 1) ? $kinds->first()->getLabel() : 'Contacts';
    }

    private function getContactsIcon(): Heroicon
    {
        $kinds = $this->getContactKinds();

        return ($kinds->count() === 1) ? $kinds->first()->getIcon() : Heroicon::Identification;
    }
}
