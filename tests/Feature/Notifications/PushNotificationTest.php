<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Jobs\DeliverNotificationPush;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserPushToken;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use App\Services\Push\PushDelivery;
use App\Services\Push\PushDeliveryFailed;
use App\Services\Push\PushNotConfigured;
use App\Services\Push\PushSender;
use App\Services\Push\PushTokenRejected;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePushSender;

/*
| R6.1: the push to a donor's phone. It carries nothing but "you have a new notification" and the notice's id, so the
| lock screen and the push service learn nothing about the donor. It goes only for a notice the donor's own list shows,
| so the list's rules (R6.4: a group switched off is not listed, a break stops operational notices) are the push's.
*/

function pushDonor(string ...$tokens): User
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    NotificationAudience::query()->where('user_id', $user->id)->delete();

    foreach ($tokens as $index => $token) {
        UserPushToken::create(['user_id' => $user->id, 'device_id' => "device-{$index}", 'token' => $token]);
    }

    return $user;
}

function pushNotice(
    User $user,
    AccountRole $role = AccountRole::Donor,
    NotificationCategory $category = NotificationCategory::Operational,
    string $message = 'Blood type O- is needed at Ormoc District Hospital',
    bool $active = true,
): Notification {
    static $sequence = 0;
    $sequence++;

    $type = NotificationType::create([
        'code' => "PUSH_TEST_{$sequence}",
        'category' => $category,
        'description' => "Push test {$sequence}",
        'active' => $active,
    ]);
    $notification = Notification::create(['type' => $type->id, 'notification' => ['message' => $message], 'created_at' => now()]);
    NotificationAudience::create(['user_id' => $user->id, 'notification_id' => $notification->id, 'role' => $role, 'read' => false]);

    return $notification;
}

function pushSender(): FakePushSender
{
    $sender = new FakePushSender;
    app()->instance(PushSender::class, $sender);

    return $sender;
}

function runPush(Notification $notification, User $user): void
{
    (new DeliverNotificationPush($notification->id, $user->id))->handle(app(PushDelivery::class));
}

it('sends the donor only a generic line and the notice id, never what the notice says (R6.1)', function (): void {
    $user = pushDonor('token-a');
    $notice = pushNotice($user, message: 'Blood type O- is needed at Ormoc District Hospital');
    $sender = pushSender();

    runPush($notice, $user);

    expect($sender->tokens())->toBe(['token-a'])
        ->and($sender->sent[0]['message']->notificationId)->toBe($notice->id)
        ->and(json_encode($sender->sent[0]['message']))->not->toContain('O-')->not->toContain('Hospital');
});

it('pushes a donor notice and a security notice for every role, but not a staff-role or every-role operational one (R6.1)', function (AccountRole $role, NotificationCategory $category, bool $pushed): void {
    $user = pushDonor('token-a');
    $notice = pushNotice($user, $role, $category);
    $sender = pushSender();

    runPush($notice, $user);

    expect($sender->sent)->toHaveCount($pushed ? 1 : 0);
})->with([
    'donor notice' => [AccountRole::Donor, NotificationCategory::Operational, true],
    'security notice for every role' => [AccountRole::All, NotificationCategory::Security, true],
    'operational notice for every role' => [AccountRole::All, NotificationCategory::Operational, false],
    'notice for the donor\'s staff role' => [AccountRole::BloodBankStaff, NotificationCategory::Operational, false],
]);

it('does not push a notice the donor has read, deleted, or that is no longer active, or when the account is deactivated (R6.1, R2.1)', function (string $case): void {
    $user = pushDonor('token-a');
    $notice = pushNotice($user, active: $case !== 'inactive type');
    $receipt = NotificationAudience::query()->where('notification_id', $notice->id)->first();

    match ($case) {
        'read' => $receipt->update(['read' => true]),
        'deleted' => $receipt->update(['dismissed_at' => now()]),
        'deactivated' => $user->donorAccount->update(['active_status' => 'DEACTIVATED']),
        default => null,
    };
    $sender = pushSender();

    runPush($notice, $user);

    expect($sender->sent)->toBeEmpty();
})->with(['read', 'deleted', 'inactive type', 'deactivated']);

it('pushes to every phone the donor has signed in on (R6.1)', function (): void {
    $user = pushDonor('token-a', 'token-b');
    $notice = pushNotice($user);
    $sender = pushSender();

    runPush($notice, $user);

    expect($sender->tokens())->toEqualCanonicalizing(['token-a', 'token-b']);
});

it('forgets a token the push service says is gone and still reaches the donor\'s other phone (R6.1)', function (): void {
    $user = pushDonor('token-gone', 'token-ok');
    $notice = pushNotice($user);
    $sender = pushSender()->failFor('token-gone', new PushTokenRejected);

    runPush($notice, $user);

    expect($sender->tokens())->toBe(['token-ok'])
        ->and(UserPushToken::query()->where('user_id', $user->id)->pluck('token')->all())->toBe(['token-ok']);
});

it('lets the queue try again when the push service is down, keeping the token (R6.1)', function (): void {
    $user = pushDonor('token-a', 'token-b');
    $notice = pushNotice($user);
    $sender = pushSender()->failFor('token-a', new PushDeliveryFailed('FCM answered 503'));

    expect(fn () => runPush($notice, $user))->toThrow(PushDeliveryFailed::class);

    expect($sender->tokens())->toBe(['token-b'])
        ->and(UserPushToken::query()->where('user_id', $user->id)->count())->toBe(2);
});

it('is skipped, not failed, when the server has no way to send a push (R6.1)', function (): void {
    $user = pushDonor('token-a');
    $notice = pushNotice($user);
    pushSender()->failFor('token-a', new PushNotConfigured('No credentials.'));

    runPush($notice, $user);

    expect(UserPushToken::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('on a guarded server pushes only to donors whose verified contact is one of the team\'s (OUTBOUND_GUARD)', function (bool $teamContact, int $expected): void {
    config()->set('outbound.guard', true);
    config()->set('uat.emails', ['tester@example.org']);
    config()->set('uat.phones', []);
    $user = pushDonor('token-a');
    Contact::factory()->create([
        'claiming_user_id' => $user->id,
        'kind' => 'EMAIL',
        'contact' => $teamContact ? 'Tester@Example.org' : 'stranger@example.org',
        'verified_at' => now(),
    ]);
    $notice = pushNotice($user);
    $sender = pushSender();

    runPush($notice, $user);

    expect($sender->sent)->toHaveCount($expected);
})->with([
    'a team contact' => [true, 1],
    'a stranger' => [false, 0],
]);

it('queues a push for each recipient who has a phone, the eligibility reminder included (R6.1, R6.3)', function (string $code): void {
    Queue::fake([DeliverNotificationPush::class]);
    NotificationType::query()->firstOrCreate(['code' => $code], ['category' => NotificationCategory::Operational, 'description' => $code, 'active' => true]);
    $first = pushDonor('token-a');
    $second = pushDonor('token-b');
    $withoutPhone = pushDonor();

    $notification = app(NotificationService::class)->create(
        $code,
        ['message' => 'Hello'],
        [new NotificationRecipient($first, AccountRole::Donor), new NotificationRecipient($second, AccountRole::Donor), new NotificationRecipient($withoutPhone, AccountRole::Donor)],
    );

    Queue::assertPushed(DeliverNotificationPush::class, 2);
    Queue::assertPushed(DeliverNotificationPush::class, fn (DeliverNotificationPush $job): bool => $job->notificationId === $notification->id && $job->userId === $first->id);
})->with(['BLOOD_REQUEST_MATCH', 'DONATION_ELIGIBLE']);
