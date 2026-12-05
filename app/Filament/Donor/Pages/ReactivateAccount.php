<?php

namespace App\Filament\Donor\Pages;

use App\Actions\UpdateDonorAccountStatusAction;
use App\Enums\DonorAccountStatus;
use App\Models\DonorAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * R2.1: the confirmation a self-deactivated donor sees on signing in. Reactivating
 * is explicit: signing in alone never reactivates anything. The
 * RequireDonorReactivation middleware holds the donor here until they confirm or
 * sign out.
 */
class ReactivateAccount extends Page
{
    public const SLUG = 'reactivate-account';

    protected static bool $isDiscovered = false;

    protected static string $layout = 'filament.layouts.gate';

    protected static ?string $slug = self::SLUG;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.donor.pages.reactivate-account';

    public function mount(): void
    {
        // Nothing to confirm for an account that is not deactivated.
        if ($this->account()?->active_status !== DonorAccountStatus::Deactivated) {
            $this->redirect(Filament::getUrl());
        }
    }

    public function reactivate(): void
    {
        $account = $this->account();

        if ($account?->active_status !== DonorAccountStatus::Deactivated) {
            $this->redirect(Filament::getUrl());

            return;
        }

        try {
            app(UpdateDonorAccountStatusAction::class)->handle($account, DonorAccountStatus::Active, actor: $this->user());
        } catch (ValidationException $exception) {
            Notification::make()
                ->warning()
                ->title('Could not reactivate')
                ->body($exception->errors()['active_status'][0] ?? 'Your donor access changed. Refresh the page and try again.')
                ->send();

            $this->redirect(Filament::getUrl());

            return;
        }

        Notification::make()->success()->title('Donor access reactivated')->send();

        $this->redirect(Filament::getUrl());
    }

    public function getTitle(): string|Htmlable
    {
        return 'Donor access is deactivated';
    }

    public function hasLogo(): bool
    {
        return false;
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    private function account(): ?DonorAccount
    {
        return $this->user()->donorAccount;
    }
}
