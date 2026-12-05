<?php

namespace App\Filament\Notifications;

use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Support\Label;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

abstract class NotificationFeed extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Notifications';

    protected static ?string $slug = 'notifications';

    // Reached from the bell's slide-over ("See all notifications"), not from the sidebar.
    protected static bool $shouldRegisterNavigation = false;

    public function mount(): void
    {
        $this->mountInteractsWithTable();
    }

    public function getSubheading(): ?string
    {
        $count = static::countUnread();

        return $count === 1
            ? '1 unread notification'
            : "{$count} unread notifications";
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $user = $this->currentUser();

        abort_if($user === null, 403);

        return $table
            ->query(
                static::audienceQuery($user)
                    ->select('notification_audience.*')
                    ->with('notification.type')
                    ->join('notifications', 'notifications.id', '=', 'notification_audience.notification_id')
                    ->orderByDesc('notifications.created_at')
                    ->orderByDesc('notification_audience.id'),
            )
            ->emptyStateHeading('No notifications yet')
            ->columns([
                TextColumn::make('notification.type.description')
                    ->label('Notification')
                    ->state(fn (NotificationAudience $record): string => $this->getNotificationTitle($record))
                    ->wrap(),
                TextColumn::make('notification')
                    ->label('Details')
                    ->state(fn (NotificationAudience $record): string => $this->getNotificationBody($record))
                    ->wrap(),
                TextColumn::make('notification.created_at')
                    ->label('Received')
                    ->state(fn (NotificationAudience $record) => $record->notification?->created_at)
                    ->moment()
                    ->sortable(false),
                IconColumn::make('read')
                    ->label('Read')
                    ->boolean(),
            ])
            // R6.1 (drafted, B169): a row opens what it is about, marking it read; one that leads nowhere is only marked read.
            ->recordAction(fn (NotificationAudience $record): ?string => app(NotificationDestination::class)->label($record) !== null
                ? 'open'
                : ($record->read ? null : 'markRead'))
            ->recordActions([
                Action::make('open')
                    ->label(fn (NotificationAudience $record): string => app(NotificationDestination::class)->label($record) ?? 'Open')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->visible(fn (NotificationAudience $record): bool => app(NotificationDestination::class)->label($record) !== null)
                    ->action(function (NotificationAudience $record): void {
                        $this->openRecord($record);
                    }),
                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->action(function (NotificationAudience $record): void {
                        $this->dismiss(static::audienceQuery($this->currentUser())->whereKey($record->getKey()));
                    }),
                Action::make('markRead')
                    ->label('Mark read')
                    ->icon(Heroicon::OutlinedCheck)
                    ->visible(fn (NotificationAudience $record): bool => ! $record->read)
                    ->action(function (NotificationAudience $record): void {
                        $this->markAsRead($record);
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('markAllRead')
                ->label('Mark all as read')
                ->icon(Heroicon::OutlinedCheck)
                ->visible(fn (): bool => $this->unreadCount() > 0)
                ->action(function (): void {
                    $this->markAllAsRead();
                }),
            Action::make('deleteAll')
                ->label('Delete all')
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Delete all notifications?')
                ->visible(fn (): bool => $this->currentUser() !== null && static::audienceQuery($this->currentUser())->exists())
                ->action(function (): void {
                    $this->dismiss(static::audienceQuery($this->currentUser()));
                }),
        ];
    }

    /** Whether Delete hides a notice and keeps its receipt (a donor's, R6.3) rather than removing it. */
    protected static function dismissesReceipts(): bool
    {
        return false;
    }

    /**
     * @param  Builder<NotificationAudience>  $receipts  the person's own
     */
    protected function dismiss(Builder $receipts): void
    {
        NotificationAudience::dismiss($receipts, static::dismissesReceipts());

        $this->resetTable();
    }

    protected function markAsRead(NotificationAudience $record): void
    {
        $user = $this->currentUser();

        if ($user === null) {
            return;
        }

        static::audienceQuery($user)
            ->whereKey($record->getKey())
            ->update(['read' => true]);

        $this->resetTable();
    }

    /** Marks the row read and goes where it leads; when what it was about is no longer the person's to open, says so. */
    protected function openRecord(NotificationAudience $record): void
    {
        $user = $this->currentUser();
        $audience = $user === null ? null : static::audienceQuery($user)->with('notification.type')->find($record->getKey());

        abort_if($audience === null, 404);

        $url = app(NotificationDestination::class)->open($audience);

        if ($url !== null) {
            $this->redirect($url);

            return;
        }

        Notification::make()->title('This is no longer available.')->warning()->send();
        $this->resetTable();
    }

    protected function markAllAsRead(): void
    {
        $user = $this->currentUser();

        if ($user === null) {
            return;
        }

        static::audienceQuery($user)
            ->unread()
            ->update(['read' => true]);

        $this->resetTable();
    }

    protected function unreadCount(): int
    {
        return static::countUnread();
    }

    protected static function countUnread(): int
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return 0;
        }

        return static::audienceQuery($user)->unread()->count();
    }

    protected static function audienceQuery(User $user): Builder
    {
        return NotificationAudience::query()
            ->forUser($user)
            ->forStaffPanel(Filament::getCurrentPanel()?->getId())
            ->withActiveType();
    }

    protected function currentUser(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }

    protected function getNotificationTitle(NotificationAudience $record): string
    {
        $type = $this->getNotificationType($record);
        $description = $type?->description;

        return filled($description)
            ? $description
            : Label::of((string) $type?->code);
    }

    protected function getNotificationBody(NotificationAudience $record): string
    {
        $payload = $record->notification?->notification ?? [];
        $message = $payload['message'] ?? $payload['body'] ?? null;

        if (filled($message) && is_scalar($message)) {
            return (string) $message;
        }

        return $this->getNotificationTitle($record);
    }

    protected function getNotificationType(NotificationAudience $record): ?NotificationType
    {
        $notification = $record->notification;

        if ($notification === null) {
            return null;
        }

        return $notification->relationLoaded('type')
            ? $notification->getRelation('type')
            : $notification->type()->first();
    }
}
