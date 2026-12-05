<?php

namespace App\Filament\Auth;

// use App\Models\Contact;
use App\Exceptions\CodeNotSent;
use App\Filament\Forms\CodeInput;
use App\Models\Contact;
use App\Models\User;
use App\Services\Auth\LoginChallengeService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Base login page shared by the admin and facility panels.
 *
 * Extends Filament's login with the R1.6/R1.7 device-trust flow:
 *
 * 1. After the password passes, the R1.7 formula decides whether
 *    an OTP challenge is run (untrusted device or unverified login contact).
 * 2. When a challenge is due, a code is issued, the credentials form is
 *    replaced by a two-step OTP form, and a session-scoped device id is
 *    queued as a one-year `device_id` cookie.
 * 3. Submitting a valid code verifies the contact, trusts the device, and
 *    completes the sign-in (R1.6-d).
 *
 * @property-read Schema $otpChallengeForm
 */
abstract class Login extends BaseLogin
{
    /** Budget for the whole credential check; nothing in this app reads auth.timebox_duration. */
    private const TIMEOUT_MS = 200_000;

    /**
     * The sign-in button starts disabled; Filament's button enables itself once the page's scripts are running. A
     * submit sent before that is handled by the browser, not Livewire: the page reloads and the inputs are empty.
     */
    private const READY_WHEN_LOADED = ['disabled' => true];

    /**
     * A little wider than the panels' narrow sign-in card: "Verify & sign in" with the spinner of a button that is working does not fit
     * on one line in it. The width belongs to the page, so it is the same on both steps.
     */
    protected Width|string|null $maxWidth = Width::Medium;

    #[Locked]
    public ?string $userUndertakingLoginChallenge = null;

    public ?string $loginChallengeDeviceId = null;

    public function authenticate(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();

        /** @var SessionGuard $authGuard */
        $authGuard = Filament::auth();

        $credentials = $this->getCredentialsFromFormData($data);
        $remember = $data['remember'] ?? false;

        $user = $this->authenticateCredentials($authGuard, $credentials, $remember);
        $contact = $this->getLoginContact($user, $authGuard, $credentials);

        if ($this->shouldPauseForLoginChallenge($user, $contact)) {
            return null;
        }

        // Credentials are deliberately re-checked after the challenge so that
        // password and panel access changes made during the challenge are
        // observed before login.
        if (! $authGuard->attemptWhen($credentials, fn (Authenticatable $authedUser): bool => $this->isUserAllowedToAccessPanel($authedUser), $remember)) {
            $this->throwFailureValidationException();
        }

        session()->regenerate();

        return app(LoginResponse::class);
    }

    /**
     * Validate credentials and panel access inside the same timing window.
     *
     * @param  array<string, mixed>  $credentials
     */
    private function authenticateCredentials(SessionGuard $authGuard, array $credentials, bool $remember): User
    {
        $authProvider = $authGuard->getProvider();

        return app(Timebox::class)->call(function (Timebox $timebox) use ($authProvider, $authGuard, $credentials, $remember): User {
            $this->fireAttemptingEvent($authGuard, $credentials, $remember);

            $user = $authProvider->retrieveByCredentials($credentials);

            if ((! $user) || (! $authProvider->validateCredentials($user, $credentials))) {
                $this->clearLoginChallengeState();
                $this->fireFailedEvent($authGuard, $user, $credentials);
                $this->throwFailureValidationException();
            }

            // Panel access is part of credential validation: an inaccessible
            // account must not receive an OTP challenge.
            if (! $this->isUserAllowedToAccessPanel($user)) {
                $this->clearLoginChallengeState();
                $this->fireFailedEvent($authGuard, $user, $credentials);
                $this->throwFailureValidationException();
            }

            $timebox->returnEarly();

            return $user;
        }, self::TIMEOUT_MS);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function getLoginContact(User $user, SessionGuard $authGuard, array $credentials): Contact
    {
        $contact = $user->emailContact;

        if ($contact !== null) {
            return $contact;
        }

        $this->clearLoginChallengeState();
        $this->fireFailedEvent($authGuard, $user, $credentials);
        $this->throwFailureValidationException();
    }

    private function shouldPauseForLoginChallenge(User $user, Contact $contact): bool
    {
        $isSubmittingChallenge = filled($this->userUndertakingLoginChallenge)
            && (decrypt($this->userUndertakingLoginChallenge) === $user->getAuthIdentifier());

        if (! $isSubmittingChallenge) {
            $challengeService = app(LoginChallengeService::class);
            $this->loginChallengeDeviceId = $challengeService->resolveDeviceId($this->loginChallengeDeviceId);

            // R1.7: challenge_required = untrusted device OR unverified login
            // contact. The decision never reads login_otp_challenges rows.
            try {
                $challengePending = $challengeService->resolveChallenge($user, $contact, $this->loginChallengeDeviceId);
            } catch (CodeNotSent) {
                // No challenge is left pending, so the person stays on the credentials form with the reason.
                throw ValidationException::withMessages(['data.email' => CodeNotSent::MESSAGE]);
            }

            if ($challengePending) {
                $this->userUndertakingLoginChallenge = encrypt($user->getAuthIdentifier());

                return true;
            }

            return false;
        }

        $this->otpChallengeForm->validate();

        $otpCode = (string) ($this->otpChallengeForm->getState()['otp'] ?? '');
        $challengeService = app(LoginChallengeService::class);

        $challengeService->verifyChallenge(
            $user,
            $contact,
            $this->loginChallengeDeviceId ?? $challengeService->resolveDeviceId(null),
            $otpCode,
        );

        $this->clearLoginChallengeState();

        return false;
    }

    private function clearLoginChallengeState(): void
    {
        $this->userUndertakingLoginChallenge = null;
        $this->loginChallengeDeviceId = null;
    }

    public function defaultOtpChallengeForm(Schema $schema): Schema
    {
        return $schema
            ->components(function (): array {
                if (blank($this->userUndertakingLoginChallenge)) {
                    return [];
                }

                return [
                    $this->getOtpCodeFormComponent(),
                ];
            })
            ->statePath('data.otpChallenge');
    }

    public function otpChallengeForm(Schema $schema): Schema
    {
        return $schema;
    }

    protected function getOtpCodeFormComponent(): Component
    {
        return CodeInput::make('otp')
            ->label('One-time code')
            ->fillWidth()
            // The Verify & sign in button already shows that it is working.
            ->showVerifying(false)
            ->required()
            ->helperText('Enter the six-digit code sent to the email address you signed in with.');
    }

    public function getHeading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingLoginChallenge)) {
            return 'Verify this device';
        }

        return parent::getHeading();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingLoginChallenge)) {
            return new HtmlString('We sent a six-digit code to your inbox. Enter it below to finish signing in from this device.');
        }

        return $this->getAudienceSubheading() ?? parent::getSubheading();
    }

    /**
     * Label naming which kind of account signs in here, so a person landing on
     * the wrong panel's login form can tell at a glance. Each panel's Login
     * subclass supplies its own; `null` leaves Filament's default subheading.
     */
    protected function getAudienceSubheading(): ?string
    {
        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                $this->getFormContentComponent(),
                $this->getOtpChallengeFormContentComponent(),
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
            ]);
    }

    protected function getAuthenticateFormAction(): Action
    {
        return parent::getAuthenticateFormAction()->extraAttributes(self::READY_WHEN_LOADED);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('authenticate')
            ->footer([
                Actions::make($this->getFormActions())
                    ->alignment($this->getFormActionsAlignment())
                    ->fullWidth($this->hasFullWidthFormActions())
                    ->key('form-actions'),
            ])
            ->visible(fn (): bool => blank($this->userUndertakingLoginChallenge));
    }

    public function getOtpChallengeFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('otpChallengeForm')])
            ->id('otpChallengeForm')
            ->livewireSubmitHandler('authenticate')
            ->footer([
                Actions::make($this->getOtpChallengeFormActions())
                    ->alignment($this->getFormActionsAlignment())
                    ->fullWidth($this->hasFullWidthFormActions()),
            ])
            ->visible(fn (): bool => filled($this->userUndertakingLoginChallenge));
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getOtpChallengeFormActions(): array
    {
        return [
            Action::make('authenticate')
                ->label('Verify & sign in')
                ->submit('authenticate')
                ->extraAttributes(self::READY_WHEN_LOADED),
            $this->getResendOtpAction(),
        ];
    }

    protected function getResendOtpAction(): Action
    {
        return Action::make('resendOtp')
            ->label('Resend code')
            ->color('gray')
            ->action(function (): void {
                $this->resendOtp();
            });
    }

    public function resendOtp(): void
    {
        $user = $this->getUserUndertakingLoginChallenge();

        $contact = $user?->emailContact;

        if ($user === null || $contact === null) {
            return;
        }

        try {
            app(LoginChallengeService::class)->issue(
                $user,
                $contact,
                $this->loginChallengeDeviceId ?? app(LoginChallengeService::class)->resolveDeviceId(null),
            );

            Notification::make()
                ->success()
                ->title('A new code was sent')
                ->send();
        } catch (CodeNotSent) {
            Notification::make()
                ->warning()
                ->title('Code not sent')
                ->body(CodeNotSent::MESSAGE)
                ->send();
        } catch (ValidationException) {
            Notification::make()
                ->warning()
                ->title('A code is still active')
                ->body('Wait for the current code to expire before requesting a new one.')
                ->send();
        }
    }

    protected function getUserUndertakingLoginChallenge(): ?Authenticatable
    {
        if (blank($this->userUndertakingLoginChallenge)) {
            return null;
        }

        return Filament::auth()->getProvider()->retrieveById(decrypt($this->userUndertakingLoginChallenge));
    }
}
