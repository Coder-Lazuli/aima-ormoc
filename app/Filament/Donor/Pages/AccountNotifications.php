<?php

namespace App\Filament\Donor\Pages;

use App\Enums\DonorNotificationGroup;
use App\Filament\Concerns\SavesWebPushSubscription;
use App\Filament\Donor\Navigation\AccountSettingsSubNavigation;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Donors\DonorNotificationChoices;
use App\Services\Push\PushPanel;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * R6.4: what the donor hears about. A break pauses every reminder and update for a while; outside a break the donor
 * switches off the groups they do not want. One setting for the donor, whatever contacts they have. Security notices
 * are not on this page because they cannot be switched off.
 */
class AccountNotifications extends Page
{
    use SavesWebPushSubscription;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'account-notifications';

    protected static ?string $title = 'Notifications';

    protected static ?string $navigationLabel = 'Notifications';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill($this->savedChoices());
        $this->webPushOn = $this->hasWebPush();
    }

    public function getSubNavigation(): array
    {
        return AccountSettingsSubNavigation::items();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components(array_map(
                fn (DonorNotificationGroup $group): Toggle => Toggle::make("groups.{$group->value}")
                    ->label($group->getLabel())
                    ->helperText($group->description())
                    ->disabled(fn (): bool => $this->breakRunning() !== null),
                DonorNotificationGroup::cases(),
            ))
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Take a break')
                ->description('Pause every reminder and update for a while. Security notices about your account still arrive.')
                ->schema([
                    TextEntry::make('break_status')
                        ->hiddenLabel()
                        ->state(fn (): string => ($until = $this->breakRunning()) === null
                            ? 'You are not on a break.'
                            : 'You are on a break until '.$until->format('F j, Y').'.'),
                    Actions::make([$this->startBreakAction(), $this->endBreakAction()]),
                ]),
            Section::make('What you hear about')
                ->description(fn (): string => $this->breakRunning() === null
                    ? 'Switch off what you do not want. A group you switch off is not sent to any of your contacts and does not appear in your notifications.'
                    : 'Your break is on, so these are paused and cannot be changed. Your choices come back when it ends.')
                ->schema([
                    Form::make([EmbeddedSchema::make('form')])
                        ->id('notificationChoicesForm')
                        ->livewireSubmitHandler('save')
                        ->footer([
                            Actions::make([
                                Action::make('save')
                                    ->label('Save choices')
                                    ->submit('save')
                                    ->visible(fn (): bool => $this->breakRunning() === null),
                            ]),
                        ]),
                ]),
            // Only where the server can send one: without its keys the page does not offer a button that cannot work.
            Section::make('Push notifications')
                ->description('Be told on this browser when there is a new notification, even with this site closed. It says only that there is one; the notification itself opens here. Each browser is turned on separately.')
                ->visible(fn (): bool => self::serverCanPushToBrowsers())
                ->schema([
                    View::make('filament.partials.web-push-device')
                        ->columnSpanFull()
                        ->key('web-push-device'),
                ]),
        ]);
    }

    public function save(): void
    {
        if ($this->breakRunning() !== null) {
            return;
        }

        // The form carries every group, so each is set; the rules (and the refusal during a break) are the service's.
        app(DonorNotificationChoices::class)->save($this->account(), $this->form->getState()['groups'] ?? []);

        Notification::make()->success()->title('Choices saved')->send();
    }

    public function startBreakAction(): Action
    {
        return Action::make('startBreak')
            ->label('Start a break')
            ->icon('heroicon-o-pause-circle')
            ->color('gray')
            ->visible(fn (): bool => $this->breakRunning() === null)
            ->modalHeading('Start a break?')
            ->modalDescription('You stop getting reminders and updates until the break ends. Security notices still arrive.')
            ->modalSubmitActionLabel('Start break')
            ->schema([
                // The donor chooses the length: a number and a unit. Six months is the suggestion; the rules (at least 1,
                // up to a year) are the service's, which the donor API shares.
                Grid::make(2)->schema([
                    TextInput::make('amount')
                        ->label('For')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->default(6)
                        ->required(),
                    Select::make('unit')
                        ->label('Unit')
                        ->options(DonorNotificationChoices::BREAK_UNITS)
                        ->default('months')
                        ->selectablePlaceholder(false)
                        ->required(),
                ]),
            ])
            ->action(function (array $data): void {
                try {
                    app(DonorNotificationChoices::class)->startBreak($this->account(), (int) $data['amount'], (string) $data['unit']);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('The break was not started')
                        ->body(collect($exception->errors())->flatten()->first())
                        ->send();

                    return;
                }

                $this->form->fill($this->savedChoices());

                Notification::make()->success()->title('Break started')->send();
            });
    }

    public function endBreakAction(): Action
    {
        return Action::make('endBreak')
            ->label('End the break')
            ->icon('heroicon-o-play-circle')
            ->color('gray')
            ->visible(fn (): bool => $this->breakRunning() !== null)
            ->requiresConfirmation()
            ->modalHeading('End your break?')
            ->modalDescription('You start getting reminders and updates again, as you chose on this page.')
            ->modalSubmitActionLabel('End break')
            ->action(function (): void {
                app(DonorNotificationChoices::class)->endBreak($this->account());

                Notification::make()->success()->title('Break ended')->send();
            });
    }

    /** When the running break ends, or null when there is none. */
    private function breakRunning(): ?Carbon
    {
        return app(DonorNotificationChoices::class)->breakUntil($this->account());
    }

    /** @return array{groups: array<string, bool>} */
    private function savedChoices(): array
    {
        return ['groups' => app(DonorNotificationChoices::class)->groups($this->account())];
    }

    private function account(): DonorAccount
    {
        return $this->user()->donorAccount ?? throw new LogicException('The notifications page needs a signed-in donor.');
    }

    private function user(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new LogicException('The notifications page needs a signed-in donor.');
        }

        return $user;
    }

    protected function webPushUser(): User
    {
        return $this->user();
    }

    protected function webPushPanel(): PushPanel
    {
        return PushPanel::Donor;
    }
}
