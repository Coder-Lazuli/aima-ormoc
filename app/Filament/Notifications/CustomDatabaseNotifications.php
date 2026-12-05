<?php

namespace App\Filament\Notifications;

use App\Models\NotificationAudience;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Livewire\Attributes\On;

class CustomDatabaseNotifications extends DatabaseNotifications
{
    /** How many notices the slide-over lists, read or not; the Notifications page has the rest. */
    public const LIMIT = 10;

    public function getNotifications(): DatabaseNotificationCollection
    {
        return $this->getNotificationsQuery()->limit(self::LIMIT)->get();
    }

    public function isPaginated(): bool
    {
        return false;
    }

    public function getNotificationsQuery(): Builder|Relation
    {
        return $this->audienceQuery()
            ->with('notification.type')
            ->newestFirst();
    }

    public function getUnreadNotificationsQuery(): Builder|Relation
    {
        return $this->audienceQuery()->unread();
    }

    public function getNotification(DatabaseNotification $notification): Notification
    {
        $action = $notification->unread()
            ? Action::make('markAsRead')->label('Mark read')->markAsRead()
            : Action::make('markAsUnread')->label('Mark unread')->markAsUnread();

        $actions = [$action];

        // Delete sits beside Mark read, and the close X is hidden (the view). It removes a staff member's notice and hides a
        // donor's, whose receipt stays for the quiet period (R6.3).
        $actions[] = Action::make('deleteNotification')
            ->label('Delete')
            ->color('danger')
            ->dispatchSelf('deleteNotification', ['id' => (string) $notification->getKey()]);

        return parent::getNotification($notification)->actions($actions);
    }

    /**
     * R6.1 (drafted, B169): clicking a notice marks it read and goes to what it is about. A notice that leads nowhere is only marked
     * read; one whose target is no longer the viewer's to open says so and stays on the page. Only the person's own receipts are found.
     */
    public function openNotification(string $id): void
    {
        abort_unless(ctype_digit($id), 404);

        $this->ensureTenant();

        $audience = $this->audienceQuery()->with('notification.type')->find((int) $id);
        abort_if($audience === null, 404);

        $destination = app(NotificationDestination::class);
        $url = $destination->open($audience);

        if ($url !== null) {
            $this->redirect($url);

            return;
        }

        if ($destination->label($audience) !== null) {
            Notification::make()->title('This is no longer available.')->warning()->send();
        }
    }

    /** What the card says it leads to, or null when it leads nowhere (the card is then not a link). */
    public function destinationLabel(DatabaseNotification $notification): ?string
    {
        return $notification instanceof NotificationAudience ? app(NotificationDestination::class)->label($notification) : null;
    }

    #[On('deleteNotification')]
    public function deleteNotification(string $id): void
    {
        if (! ctype_digit($id)) {
            return;
        }

        NotificationAudience::dismiss($this->audienceQuery()->whereKey((int) $id), $this->isDonorPanel());
    }

    private function isDonorPanel(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'donor';
    }

    public function markAllNotificationsAsRead(): void
    {
        $this->audienceQuery()
            ->unread()
            ->update(['read' => true]);
    }

    public function clearNotifications(): void
    {
        NotificationAudience::dismiss($this->audienceQuery(), $this->isDonorPanel());
    }

    public function clearNotificationsAction(): Action
    {
        return parent::clearNotificationsAction()
            ->label('Delete all');
    }

    #[On('notificationClosed')]
    public function removeNotification(string $id): void
    {
        if (Filament::getCurrentPanel()?->getId() === 'donor' || ! ctype_digit($id)) {
            return;
        }

        $this->audienceQuery()
            ->whereKey((int) $id)
            ->delete();
    }

    #[On('markedNotificationAsRead')]
    public function markNotificationAsRead(string $id): void
    {
        if (! ctype_digit($id)) {
            return;
        }

        $this->audienceQuery()
            ->whereKey((int) $id)
            ->update(['read' => true]);
    }

    #[On('markedNotificationAsUnread')]
    public function markNotificationAsUnread(string $id): void
    {
        if (! ctype_digit($id)) {
            return;
        }

        $this->audienceQuery()
            ->whereKey((int) $id)
            ->update(['read' => false]);
    }

    public function getAllNotificationsUrl(): ?string
    {
        // Account settings is outside the tenant routes: the person's own facility stands in (main's fix for the bell failing there).
        $this->ensureTenant();

        $panel = Filament::getCurrentPanel();
        $page = collect($panel?->getPages() ?? [])
            ->first(fn (string $page): bool => is_subclass_of($page, NotificationFeed::class));

        if ($page === null) {
            return null;
        }

        if (! $panel->hasTenancy()) {
            return $page::getUrl();
        }

        // A staff member with no accessible facility has none to link to.
        $tenant = Filament::getTenant();

        return $tenant === null ? null : $page::getUrl(tenant: $tenant);
    }

    /**
     * The account settings page is not inside a facility's address, so the bell there (and every request it makes) has no facility to
     * build the facility's pages for. The person's own facility stands in, as it does when they sign in, so the links the bell makes
     * (See all notifications, a notice's destination) still resolve instead of failing the whole bell.
     */
    private function ensureTenant(): void
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasTenancy() || Filament::getTenant() !== null) {
            return;
        }

        $user = $this->getUser();

        if ($user instanceof User) {
            Filament::setTenant(Filament::getUserDefaultTenant($user), isQuiet: true);
        }
    }

    public function render(): View
    {
        return view('filament.notifications.database-notifications');
    }

    protected function audienceQuery(): Builder
    {
        $user = $this->getUser();

        abort_if($user === null, 401);

        return Filament::getCurrentPanel()?->getId() === 'donor'
            ? NotificationAudience::query()->forDonorInbox($user)
            : NotificationAudience::query()->forUser($user)->forStaffPanel(Filament::getCurrentPanel()?->getId())->withActiveType();
    }
}
