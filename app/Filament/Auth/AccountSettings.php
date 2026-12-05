<?php

namespace App\Filament\Auth;

use App\Actions\RecordPasswordChangedAction;
use App\Actions\RevokeTrustedDeviceAction;
use App\Actions\WithdrawLiveTrackingConsentAction;
use App\Filament\Auth\Concerns\InteractsWithAccountSections;
use App\Filament\Auth\Concerns\InteractsWithSelfBlockActions;
use App\Filament\Auth\Concerns\InteractsWithTrustedDeviceActions;
use App\Filament\Concerns\SavesWebPushSubscription;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\Contact;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Push\PushPanel;
use App\Support\MarkedQrCode;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\HtmlString;

/**
 * Account Settings page shared by the admin and facility panels.
 *
 * Reached from the user-menu "Account settings" entry on both panels, this is
 * the single self-service home for the signed-in user's account information:
 *
 * - Profile information (name, email, verification status)
 * - Contact information (the R1.11 self-service contact list)
 * - Security (the password change form)
 *
 * Extends Filament's EditProfile so the password form can keep editing
 * users.password directly, but drops the name/email form fields â€” users.name
 * and users.email are accessors (profile name, email contact), not columns, so
 * the default profile form could never persist them. Only the password group
 * remains, reused in both states:
 *
 * - Forced change (R1.8): while users.require_pw_change is true the page is a
 *   hard gate â€” a callout notice, a required new password with confirmation, a
 *   single save action, and a redirect back to the panel home. No current
 *   password is asked for: this path is only ever reachable with a freshly
 *   authenticated session, and the password in force is usually one staff chose
 *   for the person at creation rather than one they chose. A PASSWORD_CHANGED
 *   audit is recorded with the forced trigger, and no notice.
 * - Voluntary change: the same form shown from the account menu, still asking
 *   for the current password, no gate, no redirect. A PASSWORD_CHANGED audit is
 *   recorded with the voluntary trigger, and the person is notified. That session may
 *   have been open a long time, so the current password is what proves the
 *   person at the keyboard is the account holder.
 *
 * Reuses EditProfile::save() so validation, rate limiting, the database
 * transaction, and (importantly) the session password-hash refresh all stay
 * intact.
 */
abstract class AccountSettings extends EditProfile
{
    use InteractsWithAccountSections;
    use InteractsWithSelfBlockActions;
    use InteractsWithTrustedDeviceActions;
    use SavesWebPushSubscription;

    /**
     * Remembered before the forced update clears users.require_pw_change, so
     * afterSave()/getRedirectUrl() can still tell this save was forced.
     */
    private bool $wasForcedChange = false;

    /** Whether this save carried a new password (the field is left out of the data when it is empty). */
    private bool $passwordChanged = false;

    /**
     * The signed-in user's trusted devices, loaded once per request by the
     * R1.13 device rows and by the per-device revoke actions. Cleared when a
     * device is revoked so the row disappears on the same render.
     *
     * @var Collection<int, UserTrustedDevice>|null
     */
    private ?Collection $trustedDevices = null;

    /**
     * The signed-in user's live tracking consent row, loaded once per request
     * (null while consent is not active). Cleared after a withdrawal so the
     * section reflects the change on the same render.
     */
    private ?ConsentedLivetrackingDonorAcc $liveTrackingConsent = null;

    protected Width|string|null $maxWidth = Width::ScreenLarge;

    public function form(Schema $schema): Schema
    {
        // R1.8's forced change does not ask for the current password. The gate
        // is only reachable with a freshly authenticated session (login plus
        // R1.6/R1.7's challenge have already run), and the account's current
        // password is typically one staff chose on the person's behalf at
        // creation, not one they chose themselves â€” so requiring them to
        // reproduce it adds friction without adding a real check. Identity here
        // rests on the authenticated session.
        //
        // The voluntary path still requires it, and for a different reason:
        // that session may have been open a long time, so re-entering the
        // current password is what proves the person at the keyboard is the
        // account holder.
        $components = [
            $this->getCurrentPasswordField(),
            $this->getPasswordFormComponent()
                ->required($this->isForcedChange())
                ->validatedWhenNotDehydrated($this->isForcedChange())
                // Reusing the password you already have would leave the account
                // exactly as protected as it is now while going through a flow
                // that claims to change it â€” and on the forced path it would let
                // a person stay on a credential a staff member chose for them.
                // Checked against the stored hash, so it holds on the forced
                // path too, where the current password is never submitted.
                ->rule(function (): Closure {
                    return function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_string($value) || $value === '') {
                            return;
                        }

                        if (Hash::check($value, (string) $this->getUser()->getAuthPassword())) {
                            $fail('The new password must be different from your current password.');
                        }
                    };
                }),
            $this->getPasswordConfirmationFormComponent()
                // Filament's factory hides the confirmation until the new
                // password has something in it, so the field pops into the page
                // mid-interaction. Shown unconditionally instead: this is a
                // short two-field form, and a field that appears only after
                // you've already typed the first one reads as a glitch.
                ->visible(fn (): bool => true)
                ->validatedWhenNotDehydrated(true),
        ];

        // getCurrentPasswordField() is null on the forced path. Schema::components()
        // stores the array verbatim, so the placeholder is filtered out rather
        // than left for the renderer to trip over.
        $components = array_values(array_filter(
            $components,
            fn (mixed $component): bool => $component instanceof Component,
        ));

        if ($this->isForcedChange()) {
            array_unshift($components, $this->getForcedChangeNotice());
        }

        return $schema->components($components);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components($this->getContentSections());
    }

    /**
     * @return array<Component>
     */
    protected function getContentSections(): array
    {
        return [
            $this->getProfileInformationSection(),
            $this->getDonorCodeSection(),
            $this->getContactInformationSection(),
            $this->getTrustedDevicesSection(),
            $this->getPushSection(),
            $this->getLiveTrackingSection(),
            $this->getSecuritySection(),

            ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),

            $this->stopUsingDataSection(),
        ];
    }

    /**
     * Donor panels move donor-code display to My donor profile; the base keeps
     * it for admin/facility. Subclasses override to false to suppress it.
     */
    protected function showsDonorCodeSection(): bool
    {
        return true;
    }

    /**
     * Donor panels move location consent to My donor profile; the base keeps
     * it for admin/facility. Subclasses override to false to suppress it.
     */
    protected function showsLiveTrackingSection(): bool
    {
        return true;
    }

    /**
     * R6.1 (B178): whether this page offers push for the browser. The donor panel has it on its own Notifications page, with its
     * other notification choices.
     */
    protected function showsPushSection(): bool
    {
        return true;
    }

    public function mount(): void
    {
        parent::mount();

        $this->webPushOn = PushPanel::current() !== null && $this->hasWebPush();
    }

    /**
     * R6.1 (B178): be told on this browser of a new notification, for the panel the person is in. Offered only where the server can
     * send a browser push; each browser, and each panel in it, is turned on separately.
     */
    protected function getPushSection(): Section
    {
        return Section::make()
            ->heading('Push notifications')
            ->description('Be told on this browser when there is a new notification, even with this site closed. It says only that there is one; the Notifications page opens when you click it. Each browser is turned on separately, and signing out of this panel turns it off here.')
            ->schema([
                View::make('filament.partials.web-push-device')
                    ->columnSpanFull()
                    ->key('web-push-device'),
            ])
            ->visible(fn (): bool => $this->showsPushSection() && ! $this->isForcedChange() && self::serverCanPushToBrowsers());
    }

    protected function webPushUser(): User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : throw new \LogicException('Account settings need a signed-in person.');
    }

    protected function webPushPanel(): PushPanel
    {
        return PushPanel::current() ?? throw new \LogicException('Push is offered in the donor, facility and administrator panels only.');
    }

    protected function getDonorCodeSection(): Section
    {
        return Section::make()
            ->heading('Your donor code')
            ->description('Show this at the donation centre. Staff scan it to open your record — you do not have to type or say anything.')
            ->schema([
                TextEntry::make('donor_qr')
                    ->label('Code')
                    // The raw id as text beside the QR, not instead of it:
                    // a screen that will not scan (cracked, glare, wrong
                    // camera) must still leave the person able to act.
                    ->state(fn (): string => (string) $this->getUser()->donorAccount?->id)
                    ->copyable()
                    ->placeholder('—'),
                TextEntry::make('donor_qr_image')
                    ->label('QR code')
                    ->state(fn (): Htmlable => new HtmlString($this->getDonorQrCodeSvg())),
            ])
            // R1.8's gate hides every other section here, and it must
            // hide this one too: the donor code is a credential of a sort
            // and the password screen is not the place to hand it over.
            ->visible(fn (): bool => $this->showsDonorCodeSection() && ! $this->isForcedChange() && $this->getUser()->donorAccount !== null);
    }

    protected function getTrustedDevicesSection(): Section
    {
        return Section::make()
            ->heading('Trusted devices')
            ->description('Devices that have passed verification and can sign in without a one-time code.')
            // A closure so the rows are rebuilt on every render: an
            // array would freeze the list while the schema is built,
            // before a revoke action for the request has run.
            ->schema(fn (): array => $this->getTrustedDeviceRows())
            ->visible(fn (): bool => ! $this->isForcedChange());
    }

    protected function getLiveTrackingSection(): Section
    {
        return Section::make()
            ->heading('Live location tracking')
            ->description('Consent lets registered blood-service facilities see which barangay you are in during a donation appointment.')
            ->schema(fn (): array => $this->getLiveTrackingConsentRows())
            ->visible(fn (): bool => $this->showsLiveTrackingSection() && ! $this->isForcedChange() && $this->hasLiveTrackingConsent());
    }

    protected function getSecuritySection(): Section
    {
        return Section::make()
            ->heading('Security')
            ->description('Keep your account secure by changing your password.')
            ->schema([
                $this->getFormContentComponent(),
            ]);
    }

    /**
     * R1.13 â€” the per-device revoke action. Revoking deletes the trust row and
     * that device's Sanctum tokens in one action, so the device has to pass a
     * fresh challenge the next time it signs in (R1.6).
     */
    protected function getRevokeDeviceAction(UserTrustedDevice $device): Action
    {
        return Action::make("revoke-device-{$device->getKey()}")
            ->label('Revoke')
            ->icon(Heroicon::OutlinedXMark)
            ->color('gray')
            ->outlined()
            ->size(Size::ExtraSmall)
            // The device in use cannot be revoked here: that would end this very session, which Sign out is for.
            ->disabled(fn (): bool => $this->isCurrentDevice($device))
            ->tooltip(fn (): ?string => $this->isCurrentDevice($device) ? 'This is the device you are using.' : null)
            ->requiresConfirmation()
            ->modalHeading('Revoke this device')
            ->modalDescription('Signing in from this device will require a new one-time code.')
            ->modalSubmitActionLabel('Revoke')
            ->action(function () use ($device): void {
                // Drop the memoized list so the revoked row disappears on the
                // render that follows this action.
                $this->trustedDevices = null;

                app(RevokeTrustedDeviceAction::class)->handle($this->getUser(), $device, (string) request()->cookie('device_id', ''));

                Notification::make()
                    ->success()
                    ->title('Device revoked')
                    ->body('Signing in on that device will require a one-time code again.')
                    ->send();
            });
    }

    /**
     * R2.4 â€” withdraw live location tracking consent. The row is hard-deleted
     * (cascading the per-barangay locations) and the event audited.
     */
    protected function getWithdrawLiveTrackingAction(): Action
    {
        return Action::make('withdraw-live-tracking-consent')
            ->label('Withdraw consent')
            ->icon(Heroicon::OutlinedMapPin)
            ->color('danger')
            ->outlined()
            ->size(Size::Small)
            ->requiresConfirmation()
            ->modalHeading('Withdraw live location tracking consent?')
            ->modalDescription('Your current barangay will stop being shared and the stored tracking record will be deleted. This cannot be undone.')
            ->modalSubmitActionLabel('Withdraw consent')
            ->action(function (): void {
                $account = $this->getUser()->donorAccount;

                if ($account === null) {
                    return;
                }

                app(WithdrawLiveTrackingConsentAction::class)->handle($account, $this->getUser());

                // Drop the memoized consent so the section reflects the
                // withdrawal on the render that follows this action.
                $this->liveTrackingConsent = null;

                Notification::make()
                    ->success()
                    ->title('Consent withdrawn')
                    ->body('Live location tracking is no longer active for your donor account.')
                    ->send();
            });
    }

    public function hasLiveTrackingConsent(): bool
    {
        return $this->getLiveTrackingConsent() !== null;
    }

    /**
     * R8.1-TAC: the donor's code is `donor_accounts.id`, rendered on this page.
     *
     * Inline SVG from the server rather than a JS-drawn code: it needs no build
     * step, no public asset, and prints or exports without a client-side
     * round trip. The library is a direct composer dependency for exactly this.
     */
    private function getDonorQrCodeSvg(): string
    {
        $code = (string) $this->getUser()->donorAccount?->id;

        if ($code === '') {
            return '';
        }

        return MarkedQrCode::svg($code);
    }

    /**
     * @return array<Component>
     */
    private function getLiveTrackingConsentRows(): array
    {
        $consent = $this->getLiveTrackingConsent();

        if ($consent === null) {
            return [Text::make('Live location tracking consent is not active.')];
        }

        return [
            Grid::make(['default' => 1])
                ->schema([
                    TextEntry::make('live_tracking_consented_at')
                        ->label('Consented')
                        ->moment()
                        ->state($consent->consented_at)
                        ->afterContent(
                            Actions::make([$this->getWithdrawLiveTrackingAction()])
                        ),
                ]),
        ];
    }

    protected function getLiveTrackingConsent(): ?ConsentedLivetrackingDonorAcc
    {
        return $this->liveTrackingConsent ??= ConsentedLivetrackingDonorAcc::query()
            ->where('donor_acc_id', $this->getUser()->donorAccount?->id)
            ->first();
    }

    /**
     * One row per trusted device: its label, when it was last used, and the
     * R1.13 revoke action. Rendered as schema rows rather than a table because
     * the list lives inside this page's content schema.
     *
     * @return array<Component>
     */
    private function getTrustedDeviceRows(): array
    {
        $devices = $this->getTrustedDevices();
        if ($devices->isEmpty()) {
            return [Text::make('No trusted devices on file.')];
        }

        $actions = $this->getTrustedDeviceActions();

        return $devices
            ->map(fn (UserTrustedDevice $device): Grid => Grid::make(['default' => 1])
                ->schema([
                    TextEntry::make($this->getTrustedDeviceLabel($device))
                        ->state($this->describeTrustedDevice($device))
                        ->color('gray')
                        ->afterContent(
                            Actions::make([$actions["revoke-device-{$device->getKey()}"]])
                        ),
                ]))
            ->all();
    }

    /**
     * The row's label. DeviceTrustService derives the label from the
     * User-Agent when the device is first trusted (R1.6), and falls back to the
     * platform when the User-Agent could not be read. The device being used
     * right now is marked, and has no Revoke button.
     */
    private function getTrustedDeviceLabel(UserTrustedDevice $device): string
    {
        $label = $device->label ?? $device->platform;

        return $this->isCurrentDevice($device) ? "{$label} (this device)" : $label;
    }

    private function describeTrustedDevice(UserTrustedDevice $device): string
    {
        $lastUsed = $device->last_logged_in_at;

        return $lastUsed === null ? 'Never used' : 'Last used '.$lastUsed->diffForHumans();
    }

    private function isCurrentDevice(UserTrustedDevice $device): bool
    {
        $deviceId = (string) request()->cookie('device_id', '');

        return $deviceId !== '' && $device->device_id === $deviceId;
    }

    /**
     * @return Collection<int, UserTrustedDevice>
     */
    protected function getTrustedDevices(): Collection
    {
        return $this->trustedDevices ??= $this->getUser()
            ->trustedDevices()
            ->orderByDesc('last_logged_in_at')
            ->get();
    }

    public function getLayout(): string
    {
        // While the password change is still forced this page is a gate, not
        // account settings: the same chrome the Terms screen uses, without the
        // database-notifications trigger. That trigger is declared per panel and
        // has no per-page switch, so the gate layout is the only way to drop it.
        //
        // Once the change is done the page returns to Filament's normal choice,
        // which for this panel is the simple layout â€” the same as before.
        if ($this->isForcedChange()) {
            return 'filament.layouts.gate';
        }

        return parent::getLayout();
    }

    /**
     * The current-password field, omitted entirely on the forced-change path.
     *
     * Returning null rather than hiding an already-built field is deliberate.
     * Filament's inherited factory attaches both required() and the
     * current_password validation rule while constructing it, and its rules()
     * helper appends to the existing list rather than replacing it â€” so there is
     * no way to take that rule back off afterwards. Building the field only
     * when it is actually wanted is what keeps a rule requiring a value that is
     * no longer being collected off the form entirely.
     *
     * `dehydrated(false)` (inherited) still applies on the voluntary path, so
     * the current password is never written to the users row.
     */
    private function getCurrentPasswordField(): ?Component
    {
        if ($this->isForcedChange()) {
            return null;
        }

        return $this->getCurrentPasswordFormComponent()
            ->visible(fn (Get $get): bool => filled($get('password')))
            ->validatedWhenNotDehydrated(true);
    }

    protected function getForcedChangeNotice(): Callout
    {
        return Callout::make('You must change your password before continuing')
            ->warning()
            ->description('Choose and confirm a new password. You cannot access the rest of the panel until this is done.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->passwordChanged = filled($data['password'] ?? null);

        if ($this->isForcedChange()) {
            $this->wasForcedChange = true;
            $data['require_pw_change'] = false;
        }

        return $data;
    }

    public function save(): void
    {
        // Parent::save() never validates on submit â€” setState relies on live
        // field updates. Validate explicitly so the forced-change gate cannot
        // be bypassed (e.g. saving with an empty new password).
        $this->form->validate();

        parent::save();
    }

    protected function afterSave(): void
    {
        if (! $this->wasForcedChange && ! $this->passwordChanged) {
            return;
        }

        app(RecordPasswordChangedAction::class)->handle(
            $this->getUser(),
            $this->wasForcedChange ? RecordPasswordChangedAction::FORCED_FIRST_LOGIN : RecordPasswordChangedAction::VOLUNTARY,
        );

        // The app on the person's phone is signed out with the change, as their other web sessions are (R1.8).
        $this->getUser()->endAppSessions();
    }

    protected function getRedirectUrl(): ?string
    {
        if (! $this->wasForcedChange) {
            return null;
        }

        // The user flag is already false in memory by the time save() calls
        // this, so gate on the remembered flag instead of isForcedChange().
        return Filament::getUrl();
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getFormActions(): array
    {
        if ($this->isForcedChange()) {
            return [$this->getSaveFormAction()];
        }

        return parent::getFormActions();
    }

    public function getTitle(): string|Htmlable
    {
        if ($this->isForcedChange()) {
            return 'Change your password';
        }

        return 'Account Settings';
    }

    public function getSubheading(): string|Htmlable
    {
        if ($this->isForcedChange()) {
            return 'Choose a new password to continue. You cannot access the rest of the panel until this is done.';
        }

        return 'View and manage the information associated with your account.';
    }
}
