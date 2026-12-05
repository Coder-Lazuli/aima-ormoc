<?php

namespace App\Filament\Donor\Pages\Concerns;

use App\Actions\UpdateDonorAccountStatusAction;
use App\Enums\DonorAccountStatus;
use App\Filament\Donor\Pages\ReactivateAccount;
use App\Filament\Forms\CurrentPasswordInput;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait InteractsWithDonorAccess
{
    #[Locked]
    public ?int $deactivationVersion = null;

    protected function donorAccessSection(): Section
    {
        return Section::make()
            ->description('Pause your donor app access and notifications. Blood banks keep your donation records, and you can reactivate later.')
            ->schema([
                Actions::make([$this->deactivateAction()]),
            ])
            ->visible(fn (): bool => $this->getUser()->donorAccount?->active_status === DonorAccountStatus::Active);
    }

    protected function deactivateAction(): Action
    {
        return Action::make('deactivate-donor-access')
            ->label('Deactivate donor access')
            ->color('danger')
            ->outlined()
            ->hidden(fn (): bool => $this->getUser()->donorAccount?->active_status !== DonorAccountStatus::Active)
            ->requiresConfirmation()
            ->mountUsing(function (Schema $schema): void {
                $schema->fill();
                $this->deactivationVersion = (int) $this->getUser()->donorAccount?->version;
            })
            ->modalHeading('Deactivate donor access?')
            ->modalIcon(null)
            ->modalSubmitActionLabel('Deactivate donor access')
            ->modalCancelActionLabel('Cancel')
            ->schema([
                TextEntry::make('deactivation_consequences')
                    ->hiddenLabel()
                    ->state([
                        'You stop receiving donor notifications, matching to blood requests, and counting toward blood-drive donor totals.',
                        'Blood banks keep your donation records and may still contact you directly.',
                        'Your location-sharing consent and any staff or administrator access stay unchanged.',
                        'You can still visit a blood bank to donate; staff will assess your eligibility.',
                        'To return after signing out, sign in and choose Reactivate donor access.',
                    ])
                    ->bulleted(),
                CurrentPasswordInput::make('donor-access-deactivation'),
            ])
            ->action(function (): void {
                $user = $this->getUser();
                $account = $user->donorAccount;

                abort_unless($account !== null && $account->active_status === DonorAccountStatus::Active, 403);

                try {
                    app(UpdateDonorAccountStatusAction::class)->handle(
                        $account,
                        DonorAccountStatus::Deactivated,
                        baseVersion: $this->deactivationVersion,
                        actor: $user,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->warning()
                        ->title('Could not deactivate')
                        ->body($exception->errors()['active_status'][0] ?? 'Your record changed. Please refresh and try again.')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Donor access deactivated')
                    ->send();

                $this->redirect(ReactivateAccount::getUrl(panel: 'donor'));
            });
    }
}
