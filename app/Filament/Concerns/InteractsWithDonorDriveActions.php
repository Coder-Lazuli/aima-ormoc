<?php

namespace App\Filament\Concerns;

use App\Actions\MarkDriveWillingAction;
use App\Actions\WithdrawDriveWillingAction;
use App\Models\BloodDrive;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type DriveView from \App\Services\BloodDrives\DonorDriveRead
 */
trait InteractsWithDonorDriveActions
{
    /**
     * @param  DriveView  $drive
     * @return list<Action>
     */
    private function driveCardActions(array $drive, string $willingLabel = "I'm willing"): array
    {
        $id = $drive['id'];

        if ($drive['can_vote']) {
            return [
                Action::make("markWilling{$id}")
                    ->label($willingLabel)
                    ->icon(Heroicon::OutlinedHeart)
                    ->button()
                    ->labeledFrom('lg')
                    ->livewireClickHandlerEnabled(false)
                    ->extraAttributes(fn (Action $action): array => [
                        'wire:click.debounce.500ms' => $action->getClone()->livewireClickHandlerEnabled()->getLivewireClickHandler(),
                    ])
                    ->action(function () use ($id): void {
                        $this->markWilling($id);
                    }),
            ];
        }

        if ($drive['willing']) {
            return [
                Action::make("withdrawWilling{$id}")
                    ->label('Withdraw')
                    ->icon(Heroicon::Heart)
                    ->button()
                    ->labeledFrom('lg')
                    ->livewireClickHandlerEnabled(false)
                    ->extraAttributes(fn (Action $action): array => [
                        'wire:click.debounce.500ms' => $action->getClone()->livewireClickHandlerEnabled()->getLivewireClickHandler(),
                    ])
                    ->action(function () use ($id): void {
                        $this->withdrawWilling($id);
                    }),
            ];
        }

        return [];
    }

    /**
     * R5.3-EX14's cast, shared by Home and BloodDrives.
     */
    public function markWilling(int $driveId): void
    {
        $this->runVote(
            fn () => app(MarkDriveWillingAction::class)->handle($this->drive($driveId), $this->user()),
            title: 'You cannot mark yourself willing for this drive',
            success: ['You are on the list for this drive', 'We will let you know if anything changes.'],
        );
    }

    /**
     * R5.3-EX14's withdrawal.
     */
    public function withdrawWilling(int $driveId): void
    {
        $this->runVote(
            fn () => app(WithdrawDriveWillingAction::class)->handle($this->drive($driveId), $this->user()),
            title: 'You cannot withdraw from this drive',
            success: ['Withdrawn', 'You are no longer on the list for this drive.'],
        );
    }

    /**
     * @param  callable(): void  $attempt
     * @param  array{string, string}  $success  title and body
     */
    private function runVote(callable $attempt, string $title, array $success): void
    {
        try {
            $attempt();
        } catch (ValidationException $exception) {
            Notification::make()
                ->warning()
                ->title($title)
                ->body($exception->errors()['blood_drive_id'][0] ?? $title)
                ->send();

            $this->refreshCards();

            return;
        }

        Notification::make()
            ->success()
            ->title($success[0])
            ->body($success[1])
            ->send();

        $this->refreshCards();
    }

    /**
     * Drop the cached content schema so the next render rebuilds the cards.
     *
     * Filament builds (and caches) the content schema when resolving the voted
     * action, i.e. before the vote commits — rendering that cached tree would
     * keep showing the pre-vote buttons. Unsetting forces `content()` to run
     * again with the drive's new willingness.
     */
    private function refreshCards(): void
    {
        $this->cacheSchema('content', null);
    }

    private function drive(int $driveId): BloodDrive
    {
        return BloodDrive::query()->findOrFail($driveId);
    }
}
