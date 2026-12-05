<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Filament\Pages\Notifications as AdminNotifications;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

function notificationFeedUser(): User
{
    return User::factory()->create([
        'profile_id' => Profile::factory()->create()->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
    ]);
}

function notificationFeedType(string $code, bool $active = true, ?string $description = null): NotificationType
{
    return NotificationType::create([
        'code' => $code,
        'category' => NotificationCategory::Security,
        'description' => $description ?? "Description for {$code}",
        'active' => $active,
    ]);
}

function notificationFeedNotification(NotificationType $type, array $payload, $createdAt): Notification
{
    return Notification::create([
        'type' => $type->id,
        'notification' => $payload,
        'created_at' => $createdAt,
    ]);
}

function notificationFeedAudience(User $user, Notification $notification, bool $read = false): NotificationAudience
{
    return NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => AccountRole::AppAdministrator,
        'read' => $read,
    ]);
}

function useNotificationFeedAdmin(User $user): void
{
    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
}

it('shows only the current user active notifications newest first', function (): void {
    $user = notificationFeedUser();
    $otherUser = notificationFeedUser();
    $type = notificationFeedType('FEED_ORDER_TEST', true, 'Newest security alert');
    $inactiveType = notificationFeedType('FEED_INACTIVE_TEST', false);
    $older = notificationFeedNotification($type, ['message' => 'Older body'], now()->subMinutes(2));
    $newer = notificationFeedNotification($type, [], now()->subMinute());
    $inactive = notificationFeedNotification($inactiveType, ['message' => 'Hidden body'], now());
    $other = notificationFeedNotification($type, ['message' => 'Other user body'], now()->subSecond());
    $olderAudience = notificationFeedAudience($user, $older);
    $newerAudience = notificationFeedAudience($user, $newer);
    $inactiveAudience = notificationFeedAudience($user, $inactive);
    $otherAudience = notificationFeedAudience($otherUser, $other);
    useNotificationFeedAdmin($user);

    Livewire::test(AdminNotifications::class)
        ->assertCanSeeTableRecords([$newerAudience, $olderAudience], inOrder: true)
        ->assertCanNotSeeTableRecords([$otherAudience, $inactiveAudience])
        ->assertCountTableRecords(2)
        ->assertTableColumnExists('notification.type.description')
        ->assertTableColumnExists('notification')
        ->assertSee('Newest security alert')
        ->assertSee('Older body');
});

it('marks only the selected notification as read for the current user', function (): void {
    $user = notificationFeedUser();
    $otherUser = notificationFeedUser();
    $type = notificationFeedType('FEED_MARK_ONE_TEST');
    $notification = notificationFeedNotification($type, ['message' => 'Mark this read'], now());
    $audience = notificationFeedAudience($user, $notification);
    $otherAudience = notificationFeedAudience($otherUser, $notification);
    useNotificationFeedAdmin($user);

    Livewire::test(AdminNotifications::class)
        ->callTableAction('markRead', $audience->id)
        ->assertHasNoTableActionErrors();

    expect($audience->fresh()->read)->toBeTrue()
        ->and($otherAudience->fresh()->read)->toBeFalse();
});

it('marks all visible unread notifications for the current user only', function (): void {
    $user = notificationFeedUser();
    $otherUser = notificationFeedUser();
    $activeType = notificationFeedType('FEED_MARK_ALL_ACTIVE_TEST');
    $inactiveType = notificationFeedType('FEED_MARK_ALL_INACTIVE_TEST', false);
    $activeRead = notificationFeedNotification($activeType, ['message' => 'Already read'], now()->subSeconds(3));
    $activeUnread = notificationFeedNotification($activeType, ['message' => 'Active'], now()->subSecond());
    $inactive = notificationFeedNotification($inactiveType, ['message' => 'Inactive'], now()->subSecond());
    $other = notificationFeedNotification($activeType, ['message' => 'Other'], now()->subSecond());
    $readAudience = notificationFeedAudience($user, $activeRead, true);
    $activeAudience = notificationFeedAudience($user, $activeUnread);
    $inactiveAudience = notificationFeedAudience($user, $inactive);
    $otherAudience = notificationFeedAudience($otherUser, $other);
    useNotificationFeedAdmin($user);

    Livewire::test(AdminNotifications::class)
        ->callAction('markAllRead')
        ->assertHasNoActionErrors();

    expect($readAudience->fresh()->read)->toBeTrue()
        ->and($activeAudience->fresh()->read)->toBeTrue()
        ->and($inactiveAudience->fresh()->read)->toBeFalse()
        ->and($otherAudience->fresh()->read)->toBeFalse();
});

it('renders an empty feed without records', function (): void {
    $user = notificationFeedUser();
    useNotificationFeedAdmin($user);

    Livewire::test(AdminNotifications::class)
        ->assertCountTableRecords(0);
});

it('lets staff delete a notification and all of them from the page, for themselves only', function (): void {
    $user = notificationFeedUser();
    $otherUser = notificationFeedUser();
    $type = notificationFeedType('FEED_DELETE_TEST');
    $mine = notificationFeedAudience($user, notificationFeedNotification($type, ['message' => 'Mine'], now()));
    $also = notificationFeedAudience($user, notificationFeedNotification($type, ['message' => 'Also mine'], now()->subMinute()));
    $theirs = notificationFeedAudience($otherUser, notificationFeedNotification($type, ['message' => 'Theirs'], now()));
    useNotificationFeedAdmin($user);

    Livewire::test(AdminNotifications::class)
        ->callTableAction('delete', $mine)
        ->assertCanNotSeeTableRecords([$mine])
        ->assertCanSeeTableRecords([$also])
        ->callAction('deleteAll')
        ->assertCanNotSeeTableRecords([$also]);

    $this->assertModelMissing($mine);
    $this->assertModelMissing($also);
    $this->assertModelExists($theirs);
});
