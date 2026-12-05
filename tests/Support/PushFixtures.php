<?php

namespace Tests\Support;

use App\Actions\RegisterWebPushSubscriptionAction;
use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Models\AppAdminAccount;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserWebPushSubscription;
use App\Services\Push\PushPanel;
use App\Services\Push\PushSender;
use App\Services\Push\WebPushSender;
use Illuminate\Support\Str;

/** Donors, notices and subscriptions for the push tests. */
final class PushFixtures
{
    public static function donor(): User
    {
        $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
        DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
        NotificationAudience::query()->where('user_id', $user->id)->delete();

        return $user;
    }

    /** A person with an active facility staff account, who can enter the facility panel; `$role` is their account role. */
    public static function staff(string $role = 'STAFF'): User
    {
        $facility = BsfVerified::factory()->create(['kind' => 'BLOOD_BANK', 'status' => 'ACTIVE']);
        $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
        self::addStaffAccount($user, $facility, $role);
        NotificationAudience::query()->where('user_id', $user->id)->delete();

        return $user->fresh();
    }

    public static function addStaffAccount(User $user, BsfVerified $facility, string $role = 'STAFF'): BsfStaffAccount
    {
        return BsfStaffAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'bsf_verified_id' => $facility->getKey(),
            'role' => $role,
            'suspended' => false,
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_by' => $user->id,
            'updated_at' => now(),
        ]);
    }

    /** An app administrator account for a person, who can enter the admin panel. */
    public static function addAdminAccount(User $user): AppAdminAccount
    {
        return AppAdminAccount::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'suspended' => false,
            'created_by' => null,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function admin(): User
    {
        $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
        self::addAdminAccount($user);
        NotificationAudience::query()->where('user_id', $user->id)->delete();

        return $user->fresh();
    }

    public static function notice(
        User $user,
        AccountRole $role = AccountRole::Donor,
        NotificationCategory $category = NotificationCategory::Operational,
        string $message = 'Blood type O- is needed at Ormoc District Hospital',
    ): Notification {
        static $sequence = 0;
        $sequence++;

        $type = NotificationType::create([
            'code' => "PUSH_FIXTURE_{$sequence}",
            'category' => $category,
            'description' => "Push fixture {$sequence}",
            'active' => true,
        ]);
        $notification = Notification::create(['type' => $type->id, 'notification' => ['message' => $message], 'created_at' => now()]);
        NotificationAudience::create(['user_id' => $user->id, 'notification_id' => $notification->id, 'role' => $role, 'read' => false]);

        return $notification;
    }

    public static function subscription(User $user, string $deviceId = 'browser-1', ?string $endpoint = null, PushPanel $panel = PushPanel::Donor): UserWebPushSubscription
    {
        return app(RegisterWebPushSubscriptionAction::class)->register($user, $deviceId, [
            'endpoint' => $endpoint ?? "https://fcm.googleapis.com/fcm/send/{$user->id}-{$deviceId}",
            'keys' => ['p256dh' => str_repeat('p', 87), 'auth' => str_repeat('a', 22)],
        ], $panel);
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}} */
    public static function browserSubscription(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc123'): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => str_repeat('p', 87), 'auth' => str_repeat('a', 22)]];
    }

    /** Both senders swapped for ones that reach nobody. @return array{0: FakePushSender, 1: FakeWebPushSender} */
    public static function senders(): array
    {
        $phone = new FakePushSender;
        $browser = new FakeWebPushSender;
        app()->instance(PushSender::class, $phone);
        app()->instance(WebPushSender::class, $browser);

        return [$phone, $browser];
    }
}
