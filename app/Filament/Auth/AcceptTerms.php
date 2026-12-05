<?php

namespace App\Filament\Auth;

use App\Actions\AcceptTermsAction;
use App\Models\User;
use App\Support\TermsDocument;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * First-login Terms and Conditions acceptance gate.
 *
 * Shown when users.termsconditions_consented = false (including /admin/login).
 * The RequireTermsAcceptance middleware runs before RequirePasswordChange, so
 * the order is: terms acceptance -> forced password change -> panel.
 * Accepting flips the flag, enables contact notifications
 * (contacts.notify = 1 per the schema comment), and redirects onward.
 */
class AcceptTerms extends Page
{
    protected static bool $isDiscovered = false;

    /**
     * The simple (chrome-less) layout, matching the forced password-change
     * gate that runs immediately after this one.
     *
     * Filament's default page layout (components.layout.index) renders the
     * sidebar and top navigation. A user who has not accepted the terms is not
     * yet entitled to browse the panel, so exposing navigation here would offer
     * links into screens the RequireTermsAcceptance/RequirePasswordChange
     * middleware immediately bounces back — a confusing dead end. The simple
     * layout drops the sidebar and keeps only the user menu in the top-right
     * corner, so the gate reads as a focused single-purpose screen.
     *
     * EditProfile (the password gate) reaches the same layout through
     * isSimple() -> Filament::isProfilePageSimple(); a plain Page has no such
     * hook, so the layout is set directly here.
     */
    protected static string $layout = 'filament.layouts.gate';

    protected static ?string $slug = 'accept-terms';

    protected static bool $shouldRegisterNavigation = false;

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Checkbox::make('accepted')
                    ->label('I have read and agree to the Terms and Conditions.')
                    ->required()
                    ->accepted()
                    // Deliberately NOT ->live(): the footer button is toggled
                    // instantly by the script in the accept-terms view, so a
                    // server round trip on every click would be pure latency.
                    // The value still ships with the form on submit.
                    ->id('acceptTermsCheckbox')
                    ->validationMessages([
                        'accepted' => 'You must agree to the Terms and Conditions to continue.',
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        // Deliberately no ->footer() Actions here. A Filament Action renders
        // the button with x-data="filamentFormButton" and
        // x-bind:disabled="isProcessing", which Alpine re-evaluates and
        // overwrites any disabled state we set from plain JS — the button then
        // never reflects the checkbox. The view therefore renders its own
        // plain <button> inside the form, so the consent gate is owned solely
        // by vanilla JS and nothing re-applies over it. The form's
        // ->livewireSubmitHandler() still routes submission to accept().
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('acceptTermsForm')
                ->livewireSubmitHandler('accept'),
        ]);
    }

    public function accept(): void
    {
        $this->form->validate();

        /** @var User $user */
        $user = Filament::auth()->user();

        // Recorded once: a second press while the first is still on its way (the button is a plain one, with no
        // busy state) finds the terms already accepted and only carries on, instead of a second audit entry.
        app(AcceptTermsAction::class)->handle($user);

        $this->redirect($this->afterAcceptUrl($user), navigate: true);
    }

    protected function afterAcceptUrl(User $user): string
    {
        if ($user->require_pw_change) {
            return (string) Filament::getProfileUrl();
        }

        return Filament::getUrl();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Terms and Conditions';
    }

    public function getSubheading(): string|Htmlable
    {
        return 'Please read and accept the Terms and Conditions to continue.';
    }

    /**
     * Required by the simple page component, which renders the panel logo
     * above the heading. EditProfile returns false here for the same reason:
     * these are focused gate screens, so the brand mark stays out of the way.
     */
    public function hasLogo(): bool
    {
        return false;
    }

    /**
     * The simple layout centres its content vertically and caps it at the
     * panel's simplePageMaxContentWidth, which is not what a ~360-line legal
     * document needs. Widen it to the viewport so the document card gets the
     * full width the terms tables require.
     *
     * @return array<string, mixed>
     */
    protected function getLayoutData(): array
    {
        return [
            'hasTopbar' => true,
            'maxContentWidth' => Width::FiveExtraLarge,
            'maxWidth' => Width::FiveExtraLarge,
        ];
    }

    public function getTermsHtml(): Htmlable
    {
        return new HtmlString(TermsDocument::html());
    }

    protected string $view = 'filament.auth.accept-terms';
}
