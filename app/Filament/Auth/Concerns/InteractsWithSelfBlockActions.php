<?php

namespace App\Filament\Auth\Concerns;

use App\Actions\BlockProfileAction;
use App\Enums\AccountRole;
use App\Enums\ProfileBlockStatus;
use App\Enums\RoleContext;
use App\Filament\Forms\CurrentPasswordInput;
use App\Services\Access\ManageableAccounts;
use App\Services\Auth\RoleSessionManager;
use App\Support\ActorRole;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * R2.11: the person blocks their own profile, which is the withdrawal of consent R2.2 describes. Offered on every
 * panel's account settings, to every kind of user; the block signs them out at once.
 */
trait InteractsWithSelfBlockActions
{
    /** Registers the action by name on the component, as the other account-page action traits do. */
    public function cacheInteractsWithSelfBlockActions(): void
    {
        $this->cacheAction($this->stopUsingDataAction());
    }

    protected function stopUsingDataSection(): Section
    {
        return Section::make('Stop using my data')
            ->description('Withdraw your consent to the use of your data. This signs you out and suspends every access you hold.')
            ->schema([
                Actions::make([$this->stopUsingDataAction()]),
            ])
            ->visible(fn (): bool => ! $this->isForcedChange()
                && $this->getUser()->profile?->block_status === ProfileBlockStatus::Active);
    }

    protected function stopUsingDataAction(): Action
    {
        return Action::make('stop-using-my-data')
            ->label('Stop using my data')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->outlined()
            ->disabled(fn (): bool => $this->stopUsingDataRefusal() !== null)
            ->tooltip(fn (): ?string => $this->stopUsingDataRefusal())
            ->requiresConfirmation()
            ->mountUsing(fn (Schema $schema) => $schema->fill())
            ->modalHeading('Stop using your data?')
            ->modalIcon(null)
            ->modalSubmitActionLabel('Stop using my data')
            ->schema([
                TextEntry::make('stop_using_data_consequences')
                    ->hiddenLabel()
                    ->state([
                        'Every access you hold is suspended, and you are signed out now.',
                        'A donation you have in progress is cancelled.',
                        'Your details are no longer used, and you are no longer contacted. Completed donations and the blood-safety record are kept, as the law requires.',
                        'You cannot sign back in. An administrator can lift this, or a blood bank can if you come to donate, but your accesses stay suspended until someone reactivates them.',
                    ])
                    ->bulleted(),
                CurrentPasswordInput::make('self-block'),
            ])
            ->action(function (): void {
                $user = $this->getUser();

                try {
                    app(BlockProfileAction::class)->handle($user->profile, $user, $this->stopUsingDataActorRole()->value);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->warning()
                        ->title('Could not stop using your data')
                        ->body($exception->errors()['block_status'][0] ?? 'Your profile changed. Please refresh and try again.')
                        ->send();

                    return;
                }

                // The session is gone with the block, so the page is left for the sign-in page.
                $panel = Filament::getCurrentOrDefaultPanel();
                $loginUrl = $panel->getLoginUrl() ?? '/';

                app(RoleSessionManager::class)->terminate($panel->getAuthGuard(), $loginUrl);

                $this->redirect($loginUrl);
            });
    }

    private function stopUsingDataRefusal(): ?string
    {
        return app(ManageableAccounts::class)->ownBlockRefusal($this->getUser());
    }

    private function stopUsingDataActorRole(): AccountRole
    {
        return match (RoleContext::fromPanel(Filament::getCurrentOrDefaultPanel()->getId())) {
            RoleContext::AppAdministrator => AccountRole::AppAdministrator,
            RoleContext::FacilityStaff => ActorRole::forFacilityStaff($this->getUser()->bsfStaffAccount),
            default => AccountRole::Donor,
        };
    }
}
