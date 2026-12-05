<?php

namespace App\Filament\Donor\Pages;

use App\Actions\AddOwnContactAction;
use App\Filament\Forms\CodeInput;
use App\Models\Contact;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * R1.23 (B113): where a donor adds a contact to their own account, or verifies one they already hold. It is reached
 * from Account, not the sidebar, and `?contact=` names the unverified contact to verify.
 *
 * Two steps: the contact and the current password, then the code in six boxes. The contact is claimed only once the
 * code is entered, so leaving this page changes nothing. The code itself is kept by the server (AddOwnContactAction);
 * this page holds only what it may show, and says the same whatever the contact's state.
 */
class AddContact extends Page
{
    protected static ?string $title = 'Add a contact';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'add-contact';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * The contact a code was sent to and when it expires. Locked so the page cannot be handed another one.
     *
     * @var array{display: string, expires_at: string}|null
     */
    #[Locked]
    public ?array $sent = null;

    /** The person's own unverified contact being verified, named by `?contact=`; null when adding a new one. */
    #[Locked]
    public ?int $verifying = null;

    public function mount(): void
    {
        $id = request()->query('contact');
        $this->verifying = $this->person()->contacts()->whereKey(is_numeric($id) ? (int) $id : 0)->whereNull('verified_at')->value('id');

        $this->sent = app(AddOwnContactAction::class)->pendingFor($this->person());
        $this->form->fill(['contact' => $this->contactToVerify()?->contact]);
    }

    public function getTitle(): string
    {
        return $this->contactToVerify() === null ? 'Add a contact' : 'Verify your contact';
    }

    // The schema is built once and kept, so what depends on the code being sent is a closure, read again on every render.
    public function form(Schema $schema): Schema
    {
        $waiting = fn (): bool => $this->sent !== null;

        return $schema
            ->components([
                TextInput::make('contact')
                    ->label('Email address or mobile number')
                    ->helperText('A 6-digit code is sent here. The contact is added once you enter it.')
                    ->required()
                    ->maxLength(255)
                    ->visible(fn (): bool => ! $waiting()),

                TextInput::make('password')
                    ->label('Current password')
                    ->helperText('Asked so that nobody on a borrowed device can add a contact to your account.')
                    ->password()
                    ->autocomplete('current-password')
                    ->required()
                    ->visible(fn (): bool => ! $waiting()),

                Text::make(fn (): string => 'A code was sent to '.($this->sent['display'] ?? 'the contact').' if it can be added. It is good for '.AddOwnContactAction::TTL_MINUTES.' minutes.')
                    ->weight('medium')
                    ->visible($waiting),

                CodeInput::make('code')
                    ->label('Code sent to the contact')
                    ->helperText('Enter the 6-digit code from that phone or inbox.')
                    ->required(fn (): bool => $this->sent !== null)
                    ->visible($waiting),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('Each contact is proven with a code before it is added, and your other contacts are told when one is. You can hold two email addresses and two mobile numbers.')
                ->color('gray'),
            Form::make([EmbeddedSchema::make('form')])
                ->id('addContactForm')
                ->livewireSubmitHandler('submit')
                ->footer([
                    Action::make('send')
                        ->label('Send code')
                        ->icon('heroicon-o-paper-airplane')
                        ->submit('submit')
                        ->visible(fn (): bool => $this->sent === null),
                    Action::make('verify')
                        ->label('Verify')
                        ->submit('submit')
                        ->visible(fn (): bool => $this->sent !== null),
                    Action::make('another')
                        ->label('Send a new code, or use another contact')
                        ->color('gray')
                        ->action('startOver')
                        ->visible(fn (): bool => $this->sent !== null),
                    Action::make('back')
                        ->label('Back to Account')
                        ->color('gray')
                        ->url(fn (): string => AccountContacts::getUrl())
                        ->visible(fn (): bool => $this->sent === null),
                ]),
        ]);
    }

    /** Enter submits the form: it sends the code, then, once one is out, verifies it. */
    public function submit(): void
    {
        $this->sent === null ? $this->send() : $this->verify();
    }

    public function send(): void
    {
        $data = $this->form->getState();

        try {
            $this->sent = app(AddOwnContactAction::class)->sendCode($this->person(), (string) $data['contact'], $data['password'] ?? null);
        } catch (ValidationException $exception) {
            throw self::onFormFields($exception);
        } catch (AuthorizationException $exception) {
            $this->refuse($exception);

            return;
        }

        // Never kept in the page's state past the send.
        $this->data['password'] = null;
        $this->data['code'] = null;

        Notification::make()
            ->title('Code sent')
            ->body('If '.$this->sent['display'].' can be added, a code is on its way. It is good for '.AddOwnContactAction::TTL_MINUTES.' minutes.')
            ->success()
            ->send();
    }

    public function verify(): void
    {
        $data = $this->form->getState();

        try {
            $contact = app(AddOwnContactAction::class)->confirm($this->person(), (string) ($data['code'] ?? ''));
        } catch (ValidationException $exception) {
            // The code may have been spent or gone; the server's copy decides what the page shows next.
            $this->sent = app(AddOwnContactAction::class)->pendingFor($this->person());
            $this->data['code'] = null;

            throw self::onFormFields($exception);
        } catch (AuthorizationException $exception) {
            $this->refuse($exception);

            return;
        }

        Notification::make()
            ->title('Contact added')
            ->body("{$contact->contact} is now verified on your account.")
            ->success()
            ->send();

        $this->redirect(AccountContacts::getUrl());
    }

    /** Back to the first step, with the contact still filled in. */
    public function startOver(): void
    {
        $contact = $this->data['contact'] ?? null;

        $this->sent = null;
        $this->resetErrorBag();
        $this->form->fill(['contact' => $contact, 'password' => null, 'code' => null]);
    }

    private function contactToVerify(): ?Contact
    {
        return $this->verifying === null ? null : $this->person()->contacts()->whereKey($this->verifying)->whereNull('verified_at')->first();
    }

    private function refuse(AuthorizationException $exception): void
    {
        Notification::make()->danger()->title('Unable to change your contacts')->body($exception->getMessage())->send();

        $this->redirect(AccountContacts::getUrl());
    }

    /** The action names its fields plainly; the form's are under its state path. */
    private static function onFormFields(ValidationException $exception): ValidationException
    {
        return ValidationException::withMessages(
            collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ["data.{$key}" => $messages])->all(),
        );
    }

    private function person(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }
}
