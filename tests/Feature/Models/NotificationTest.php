<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\QueryException;

function notificationModelUser(): User
{
    return User::factory()->create([
        'profile_id' => Profile::factory()->create()->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
    ]);
}

it('rejects a duplicate recipient for the same notification', function (): void {
    $type = NotificationType::create([
        'code' => 'DUPLICATE_TEST',
        'category' => NotificationCategory::Security,
        'active' => true,
    ]);
    $notification = Notification::create([
        'type' => $type->id,
        'notification' => [],
        'created_at' => now(),
    ]);
    $user = notificationModelUser();

    NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => AccountRole::Donor,
    ]);

    expect(fn () => NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => AccountRole::Donor,
    ]))->toThrow(QueryException::class);
});

it('deletes audience rows when their notification is deleted', function (): void {
    $type = NotificationType::create([
        'code' => 'CASCADE_TEST',
        'category' => NotificationCategory::Operational,
        'active' => true,
    ]);
    $notification = Notification::create([
        'type' => $type->id,
        'notification' => [],
        'created_at' => now(),
    ]);
    NotificationAudience::create([
        'user_id' => notificationModelUser()->id,
        'notification_id' => $notification->id,
        'role' => AccountRole::Donor,
    ]);

    $notification->delete();

    expect(NotificationAudience::query()->where('notification_id', $notification->id)->exists())->toBeFalse();
});
