<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Jobs\DeliverNotificationContact;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\User;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;

function notificationType(string $code, NotificationCategory $category, bool $active = true): NotificationType
{
    return NotificationType::create([
        'code' => $code,
        'category' => $category,
        'active' => $active,
    ]);
}

function notificationUser(): User
{
    return User::factory()->create([
        'profile_id' => Profile::factory()->create()->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
    ]);
}

function contactEnabledUser(): User
{
    $user = notificationUser();
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'notify' => true,
        'created_at' => now(),
    ]);

    return $user;
}

it('queues contact delivery for eligible audience roles after commit', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    notificationType('QUEUED_SECURITY', NotificationCategory::Security);
    $user = contactEnabledUser();

    $notification = app(NotificationService::class)->create(
        code: 'QUEUED_SECURITY',
        payload: ['message' => 'Queued'],
        recipients: [new NotificationRecipient($user, AccountRole::Donor)],
    );

    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id
            && $job->userId === $user->id
            && $job->afterCommit,
    );
});

it('does not queue contact delivery for operational staff audiences', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    notificationType('QUEUED_OPERATIONAL_STAFF', NotificationCategory::Operational);
    $user = contactEnabledUser();

    app(NotificationService::class)->create(
        code: 'QUEUED_OPERATIONAL_STAFF',
        payload: [],
        recipients: [new NotificationRecipient($user, AccountRole::BloodBankStaff)],
    );

    Queue::assertNothingPushed();
});

it('rejects an unknown notification code without writing records', function (): void {
    expect(fn () => app(NotificationService::class)->create('UNKNOWN', []))
        ->toThrow(RuntimeException::class, 'Unknown notification type [UNKNOWN].')
        ->and(Notification::count())->toBe(0);
});

it('rejects an inactive notification type without writing records', function (): void {
    notificationType('INACTIVE', NotificationCategory::Security, false);

    expect(fn () => app(NotificationService::class)->create('INACTIVE', []))
        ->toThrow(RuntimeException::class, 'Inactive notification type [INACTIVE].')
        ->and(Notification::count())->toBe(0);
});

it('creates one typed in-app notification with recipient role context', function (): void {
    $type = notificationType('SECURITY_MESSAGE', NotificationCategory::Security);
    $user = notificationUser();

    $notification = app(NotificationService::class)->create(
        code: 'SECURITY_MESSAGE',
        payload: ['message' => 'Security changed'],
        recipients: [new NotificationRecipient($user, AccountRole::AppAdministrator)],
    );

    expect($notification->type()->is($type))->toBeTrue()
        ->and($notification->notification)->toBe(['message' => 'Security changed'])
        ->and(NotificationAudience::query()
            ->where('notification_id', $notification->id)
            ->where('user_id', $user->id)
            ->first()
            ?->role)->toBe(AccountRole::AppAdministrator);
});

it('allows security contact delivery for every concrete account role', function (AccountRole $role): void {
    $type = notificationType('SECURITY_DELIVERY', NotificationCategory::Security);
    $user = contactEnabledUser();

    expect(app(NotificationService::class)->canAttemptContactDelivery($type, $user, $role))->toBeTrue();
})->with([
    AccountRole::AppAdministrator,
    AccountRole::BloodBankAdministrator,
    AccountRole::BloodBankStaff,
    AccountRole::BloodStationAdministrator,
    AccountRole::BloodStationStaff,
    AccountRole::Donor,
]);

it('allows operational contact delivery only to donor audiences', function (AccountRole $role, bool $expected): void {
    $type = notificationType('OPERATIONAL_DELIVERY', NotificationCategory::Operational);
    $user = contactEnabledUser();

    expect(app(NotificationService::class)->canAttemptContactDelivery($type, $user, $role))->toBe($expected);
})->with([
    'donor' => [AccountRole::Donor, true],
    'blood bank administrator' => [AccountRole::BloodBankAdministrator, false],
    'blood bank staff' => [AccountRole::BloodBankStaff, false],
    'blood station administrator' => [AccountRole::BloodStationAdministrator, false],
    'blood station staff' => [AccountRole::BloodStationStaff, false],
]);

it('skips operational contact delivery when every verified contact has notifications disabled (R6.1)', function (): void {
    $type = notificationType('CONTACT_DISABLED', NotificationCategory::Operational);
    $user = notificationUser();

    expect(app(NotificationService::class)->canAttemptContactDelivery(
        $type,
        $user,
        AccountRole::Donor,
    ))->toBeFalse();
});

it('still delivers a security notice to a verified contact whose notifications are disabled (R6.1)', function (): void {
    $type = notificationType('SECURITY_MUTED_CONTACT', NotificationCategory::Security);
    $user = notificationUser();
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'notify' => false,
        'created_at' => now(),
    ]);

    expect(app(NotificationService::class)->canAttemptContactDelivery($type, $user, AccountRole::Donor))->toBeTrue()
        ->and(app(NotificationService::class)->deliverableContacts($type, $user))->toHaveCount(1);
});

it('creates one notification with one audience row for many users', function (): void {
    notificationType('BROADCAST', NotificationCategory::Operational);
    $users = collect([notificationUser(), notificationUser()]);

    $notification = app(NotificationService::class)->create(
        code: 'BROADCAST',
        payload: [],
        recipients: $users->map(
            fn (User $user): NotificationRecipient => new NotificationRecipient($user, AccountRole::Donor),
        )->all(),
    );

    expect($notification->audience()->count())->toBe(2)
        ->and($notification->audience()->pluck('user_id')->all())->toEqualCanonicalizing(
            $users->map(fn (User $user): int => $user->id)->all(),
        );
});

it('creates an in-app notification without audience rows when no recipients match', function (): void {
    notificationType('NO_RECIPIENTS', NotificationCategory::Operational);

    $notification = app(NotificationService::class)->create('NO_RECIPIENTS', []);

    expect($notification->exists)->toBeTrue()
        ->and($notification->audience()->count())->toBe(0);
});

it('rolls back the notification when any audience row cannot be inserted', function (): void {
    notificationType('ATOMIC', NotificationCategory::Security);
    $missingUser = new User;
    $missingUser->id = 999999;

    expect(fn () => app(NotificationService::class)->create(
        code: 'ATOMIC',
        payload: [],
        recipients: [new NotificationRecipient($missingUser, AccountRole::Donor)],
    ))->toThrow(QueryException::class)
        ->and(Notification::count())->toBe(0)
        ->and(NotificationAudience::count())->toBe(0);
});
