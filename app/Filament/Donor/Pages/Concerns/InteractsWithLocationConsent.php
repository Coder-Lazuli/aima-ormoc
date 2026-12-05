<?php

namespace App\Filament\Donor\Pages\Concerns;

use App\Actions\GrantLiveTrackingConsentAction;
use App\Actions\ReportLiveLocationAction;
use App\Actions\WithdrawLiveTrackingConsentAction;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\DonorAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;

trait InteractsWithLocationConsent
{
    private ?ConsentedLivetrackingDonorAcc $liveTrackingConsent = null;

    public bool $locationSharing = false;

    /** How long, in milliseconds, a change of location sharing waits after the donor's last one finished (B144). */
    public const TOGGLE_WAIT_MILLISECONDS = 2000;

    public function rendering(): void
    {
        $this->locationSharing = $this->consent() !== null;
    }

    protected function locationSharingSection(): Section
    {
        return Section::make('Location sharing')
            ->key('location-consent')
            ->description('Share your barangay to help blood banks find nearby donors (Optional).')
            ->afterHeader([
                Action::make('privacyNotice')
                    ->label('Privacy notice')
                    ->tooltip('Privacy notice')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->iconButton()
                    ->color('gray')
                    ->url(route('terms').'#part-b--data-privacy-notice')
                    ->openUrlInNewTab(),
            ])
            ->columns(2)
            ->schema([
                Toggle::make('locationSharing')
                    ->label('Location sharing')
                    ->helperText('Your browser shares your location when you turn sharing on.')
                    ->live()
                    ->dehydrated(false)
                    ->afterStateUpdated(function (bool $state): void {
                        $this->mountAction($state ? 'grantConsent' : 'withdraw-live-tracking-consent');
                    })
                    ->columnSpanFull(),
                View::make('filament.donor.partials.location-consent-device')
                    ->columnSpanFull()
                    ->key('location-consent-device'),
            ]);
    }

    protected function grantConsentAction(): Action
    {
        return Action::make('grantConsent')
            ->label('Turn on location sharing')
            ->icon(Heroicon::OutlinedPower)
            ->visible(fn (): bool => $this->consent() === null)
            ->requiresConfirmation()
            ->modalHeading('Turn on location sharing?')
            ->modalDescription('Blood-bank staff can use your approximate barangay to find nearby donors to contact. Your browser will ask for location access. Only the nearest barangay is saved, never your exact position. It is shared when you turn sharing on. On the Aima app it is refreshed automatically, about once an hour, while sharing is on. You can turn it off at any time, which permanently deletes it.')
            ->modalSubmitActionLabel('Agree and share location')
            ->action(fn () => $this->afterToggleWait(function (): void {
                $consent = app(GrantLiveTrackingConsentAction::class)->handle($this->activeDonorAccount());

                $this->liveTrackingConsent = null;
                $this->cacheSchema('content', null);
                $this->dispatch('donor-location-requested', consentId: $consent->id);
            }));
    }

    /** @param array{latitude?: mixed, longitude?: mixed} $position */
    public function reportLocation(int $consentId, array $position): bool
    {
        $account = $this->activeDonorAccount();
        $this->resetValidation();
        $validated = Validator::make(['position' => $position], [
            'position' => ['required', 'array:latitude,longitude'],
            ...ReportLiveLocationAction::rules('position.'),
        ], ReportLiveLocationAction::messages('position.'))->validate();

        $stored = app(ReportLiveLocationAction::class)->handle(
            $account,
            (float) $validated['position']['latitude'],
            (float) $validated['position']['longitude'],
            $consentId,
        );
        $this->liveTrackingConsent = null;
        $this->cacheSchema('content', null);

        if ($stored) {
            Notification::make()->success()->title('Location sharing is on')->send();
        }

        return $stored;
    }

    private function activeDonorAccount(): DonorAccount
    {
        $account = $this->getUser()->donorAccount()->active()->first();
        abort_unless($account !== null, 403);

        return $account;
    }

    protected function withdrawConsentAction(): Action
    {
        return Action::make('withdraw-live-tracking-consent')
            ->label('Turn off location sharing')
            ->icon(Heroicon::OutlinedPower)
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Withdraw live location tracking consent?')
            ->modalDescription('Your live location consent and stored live location will be permanently deleted. Your recorded home barangay and donation records will not change.')
            ->modalSubmitActionLabel('Withdraw consent')
            ->action(fn () => $this->afterToggleWait(function (): void {
                $account = $this->getUser()->donorAccount;

                if ($account === null) {
                    return;
                }

                try {
                    app(WithdrawLiveTrackingConsentAction::class)->handle($account, $this->getUser());
                } catch (ValidationException $exception) {
                    $this->liveTrackingConsent = null;
                    $this->cacheSchema('content', null);
                    $alreadyOff = $this->consent() === null;

                    Notification::make()
                        ->warning()
                        ->title($alreadyOff ? 'Consent is already off' : 'Consent could not be withdrawn')
                        ->body($exception->errors()['consent'][0] ?? 'Refresh the page and try again.')
                        ->send();

                    return;
                }

                $this->liveTrackingConsent = null;
                $this->cacheSchema('content', null);
                $this->dispatch('donor-location-withdrawn');

                Notification::make()
                    ->success()
                    ->title('Consent withdrawn')
                    ->body('Live location tracking is no longer active for your donor account.')
                    ->send();
            }));
    }

    /**
     * Runs a change of location sharing, first waiting out whatever is left of two seconds since the donor's last change
     * finished, so a quick off-and-on is spread out under the confirm button's spinner instead of being refused (B144). The
     * API refuses the same thing with a 429; the web only waits. A donor's first change never waits.
     */
    private function afterToggleWait(callable $toggle): void
    {
        $key = $this->toggleFinishedKey();
        $finishedAt = $key === null ? null : Cache::get($key);

        if (is_int($finishedAt)) {
            $remaining = self::TOGGLE_WAIT_MILLISECONDS - (now()->getTimestampMs() - $finishedAt);

            if ($remaining > 0) {
                Sleep::for($remaining)->milliseconds();
            }
        }

        try {
            $toggle();
        } finally {
            if ($key !== null) {
                Cache::put($key, now()->getTimestampMs(), now()->addSeconds(10));
            }
        }
    }

    /** The cache key holding when this donor's last change of location sharing finished, or null with no donor account. */
    private function toggleFinishedKey(): ?string
    {
        $accountId = $this->getUser()->donorAccount?->id;

        return $accountId === null ? null : 'location-toggle:finished:'.$accountId;
    }

    protected function consent(): ?ConsentedLivetrackingDonorAcc
    {
        return $this->liveTrackingConsent ??= ConsentedLivetrackingDonorAcc::query()
            ->where('donor_acc_id', $this->getUser()->donorAccount?->id)
            ->first();
    }
}
