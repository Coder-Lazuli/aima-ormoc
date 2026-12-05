<?php

namespace App\Filament\Facility\Pages;

use App\Actions\AddFacilityContactAction;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Forms\CodeInput;
use App\Models\BsfVerified;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * R3.7 — where a facility administrator adds a contact the facility shows to the public.
 * It is reached from the facility profile, not the sidebar. The contact is recorded only
 * once the code sent to it is entered, so leaving this page records nothing.
 */
class AddFacilityContact extends Page
{
    use HasGroupedBreadcrumbs;

    protected static ?string $title = 'Add a public contact';

    /** @return array<string, string> */
    protected function parentBreadcrumbs(): array
    {
        return [EditFacilityProfile::getUrl() => 'Facility profile'];
    }

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'add-contact';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * The code sent and not yet entered. Locked so the page cannot be handed another one.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $pending = null;

    public static function canAccess(): bool
    {
        $facility = Filament::getTenant();

        return $facility instanceof BsfVerified
            && (Filament::auth()->user()?->can('manageContacts', $facility) ?? false);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    // The schemas are built once and kept, so what depends on the code being sent is a
    // closure, read again on every render, not a value fixed at build time.
    //
    // Two steps, as in the verify-contact form (R1.22): the contact is entered and a code
    // sent; then the contact is named, a countdown says when another can be sent, and the
    // code goes into six boxes.
    public function form(Schema $schema): Schema
    {
        $waiting = fn (): bool => $this->pending !== null;

        return $schema
            ->components([
                TextInput::make('contact')
                    ->label('Email address or mobile number')
                    ->helperText('A code is sent here. It is shown to the public, so use one the facility is happy to publish.')
                    ->required()
                    ->maxLength(255)
                    ->visible(fn (): bool => ! $waiting()),

                Text::make(fn (): string => 'Contact: '.($this->pending['display'] ?? ''))
                    ->weight('medium')
                    ->visible($waiting),

                // The Send button with a countdown to when a new code can be sent.
                View::make('filament.forms.code-send')
                    ->viewData(fn (): array => [
                        'expiresAt' => $this->liveCodeExpiry(),
                        'proven' => false,
                        'method' => 'resendCode',
                        'sentMessage' => 'A code was sent to '.($this->pending['display'] ?? 'the contact').'. Enter it below.',
                        'idleMessage' => 'The code has expired. Send a new one, then enter it here.',
                    ])
                    ->visible($waiting),

                CodeInput::make('code')
                    ->label('Code sent to the contact')
                    ->helperText('Enter the 6-digit code from the contact\'s own phone or inbox.')
                    ->required(fn (): bool => $this->pending !== null)
                    ->visible($waiting),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('The contacts below are shown to the public on your facility\'s display, so donors and other facilities can reach you. Each one is proven with a code before it is recorded.')
                ->color('gray'),
            Form::make([EmbeddedSchema::make('form')])
                ->id('addFacilityContactForm')
                ->livewireSubmitHandler('submit')
                ->footer([
                    Action::make('send')
                        ->label('Send code')
                        ->icon('heroicon-o-paper-airplane')
                        ->submit('submit')
                        ->visible(fn (): bool => $this->pending === null),
                    Action::make('verify')
                        ->label('Verify and add')
                        ->submit('submit')
                        ->visible(fn (): bool => $this->pending !== null),
                    Action::make('another')
                        ->label('Use another contact')
                        ->color('gray')
                        ->action('useAnother')
                        ->visible(fn (): bool => $this->pending !== null),
                    Action::make('back')
                        ->label('Back to facility profile')
                        ->color('gray')
                        ->url(fn (): string => EditFacilityProfile::getUrl())
                        ->visible(fn (): bool => $this->pending === null),
                ]),
        ]);
    }

    /** Enter submits the form: it sends the code, then, once one is out, verifies it. */
    public function submit(): void
    {
        $this->pending === null ? $this->send() : $this->verify();
    }

    public function send(): void
    {
        $data = $this->form->getState();

        try {
            $this->pending = app(AddFacilityContactAction::class)->sendCode(
                $this->facility(),
                (string) $data['contact'],
                $this->actor(),
                $this->pending,
            );
        } catch (ValidationException $exception) {
            throw self::onFormFields($exception);
        }

        $this->data['code'] = null;

        Notification::make()
            ->title('Code sent')
            ->body('It was sent to '.$this->pending['display'].' and is good for '.AddFacilityContactAction::TTL_MINUTES.' minutes.')
            ->success()
            ->send();
    }

    public function verify(): void
    {
        $data = $this->form->getState();
        $pending = $this->pending;

        try {
            $contact = app(AddFacilityContactAction::class)->handle(
                $this->facility(),
                $pending,
                (string) ($data['code'] ?? ''),
                $this->actor(),
            );
        } catch (ValidationException $exception) {
            throw self::onFormFields($exception);
        } finally {
            // A wrong code is counted on the pending state; keep that count.
            $this->pending = $pending;
        }

        Notification::make()
            ->title('Contact added')
            ->body("{$contact->contact} is now shown to the public.")
            ->success()
            ->send();

        $this->redirect(EditFacilityProfile::getUrl());
    }

    /** A new code to the same contact, once the live one has expired. */
    public function resendCode(): void
    {
        if ($this->pending === null) {
            return;
        }

        // An earlier refusal is not this send's result.
        $this->resetErrorBag();

        try {
            $this->pending = app(AddFacilityContactAction::class)->sendCode(
                $this->facility(),
                (string) $this->pending['value'],
                $this->actor(),
                $this->pending,
            );
        } catch (ValidationException $exception) {
            throw self::onFormFields($exception);
        }

        $this->data['code'] = null;

        Notification::make()
            ->title('Code sent')
            ->body('It was sent to '.$this->pending['display'].' and is good for '.AddFacilityContactAction::TTL_MINUTES.' minutes.')
            ->success()
            ->send();
    }

    public function useAnother(): void
    {
        $this->pending = null;
        $this->form->fill(['contact' => null, 'code' => null]);
    }

    /** When the code in hand expires, or null when none is live. */
    private function liveCodeExpiry(): ?Carbon
    {
        $expiry = $this->pending === null ? null : Carbon::parse($this->pending['expires_at']);

        return $expiry?->isFuture() ? $expiry : null;
    }

    /** The action names its fields plainly; the form's are under its state path. */
    private static function onFormFields(ValidationException $exception): ValidationException
    {
        return ValidationException::withMessages(
            collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ["data.{$key}" => $messages])->all(),
        );
    }

    private function facility(): BsfVerified
    {
        /** @var BsfVerified */
        return Filament::getTenant();
    }

    private function actor(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }
}
