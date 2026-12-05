<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Jobs\DeliverNotificationPush;
use App\Models\Contact;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserPushToken;
use App\Models\UserWebPushSubscription;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use App\Services\Push\PushDelivery;
use App\Services\Push\PushDeliveryFailed;
use App\Services\Push\PushMessage;
use App\Services\Push\PushNotConfigured;
use App\Services\Push\PushTokenRejected;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PushFixtures as Push;

/*
| R6.1: the push to a donor's browser (B176). It follows the phone's rules exactly (a notice the donor's own list shows
| and they have not read, nothing but the generic line and the notice's id), and a donor with both a phone and a browser
| is pushed on both.
*/

function pushToBrowser(int $notificationId, User $user): void
{
    app(PushDelivery::class)->deliver($user, $notificationId);
}

it('sends the browser only the generic line, the notice id and where to open the list, never what the notice says (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user);
    $notice = Push::notice($user, message: 'Blood type O- is needed at Ormoc District Hospital');
    [, $browser] = Push::senders();

    pushToBrowser($notice->id, $user);

    $message = $browser->sent[0]['message'];
    $payload = json_decode($message->webPayload(), true);

    expect($browser->sent)->toHaveCount(1)
        ->and(array_keys($payload))->toEqualCanonicalizing(['title', 'body', 'notification_id', 'url'])
        ->and($payload['notification_id'])->toBe($notice->id)
        ->and($payload['url'])->toStartWith('/')
        ->and($message->webPayload())->not->toContain('O-')->not->toContain('Hospital');
});

it('pushes a browser only for what the donor\'s list shows and they have not read (R6.1, R2.1)', function (string $case, int $expected): void {
    $user = Push::donor();
    Push::subscription($user);
    $notice = match ($case) {
        'security for every role' => Push::notice($user, AccountRole::All, NotificationCategory::Security),
        'staff role' => Push::notice($user, AccountRole::BloodBankStaff),
        default => Push::notice($user),
    };
    $receipt = NotificationAudience::query()->where('notification_id', $notice->id)->first();

    match ($case) {
        'read' => $receipt->update(['read' => true]),
        'deleted' => $receipt->update(['dismissed_at' => now()]),
        'deactivated' => $user->donorAccount->update(['active_status' => 'DEACTIVATED']),
        default => null,
    };
    [, $browser] = Push::senders();

    pushToBrowser($notice->id, $user);

    expect($browser->sent)->toHaveCount($expected);
})->with([
    'donor notice' => ['donor notice', 1],
    'security for every role' => ['security for every role', 1],
    'staff role' => ['staff role', 0],
    'read' => ['read', 0],
    'deleted' => ['deleted', 0],
    'deactivated account' => ['deactivated', 0],
]);

it('pushes the donor\'s phone and browser both (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user, 'browser-1', 'https://fcm.googleapis.com/fcm/send/one');
    Push::subscription($user, 'browser-2', 'https://updates.push.services.mozilla.com/wpush/v2/two');
    UserPushToken::create(['user_id' => $user->id, 'device_id' => 'phone-1', 'token' => 'phone-token']);
    $notice = Push::notice($user);
    [$phone, $browser] = Push::senders();

    pushToBrowser($notice->id, $user);

    expect($phone->tokens())->toBe(['phone-token'])
        ->and($browser->endpoints())->toEqualCanonicalizing([
            'https://fcm.googleapis.com/fcm/send/one',
            'https://updates.push.services.mozilla.com/wpush/v2/two',
        ]);
});

it('forgets a subscription the push service says is gone and still reaches the donor\'s other browser (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user, 'browser-gone', 'https://fcm.googleapis.com/fcm/send/gone');
    Push::subscription($user, 'browser-ok', 'https://fcm.googleapis.com/fcm/send/ok');
    $notice = Push::notice($user);
    [, $browser] = Push::senders();
    $browser->failFor('https://fcm.googleapis.com/fcm/send/gone', new PushTokenRejected);

    pushToBrowser($notice->id, $user);

    expect($browser->endpoints())->toBe(['https://fcm.googleapis.com/fcm/send/ok'])
        ->and(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('endpoint')->all())
        ->toBe(['https://fcm.googleapis.com/fcm/send/ok']);
});

it('says in the log why a browser was dropped, so a push that never comes can be traced (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user, 'browser-gone', 'https://fcm.googleapis.com/fcm/send/gone');
    $notice = Push::notice($user);
    [, $browser] = Push::senders();
    $browser->failFor('https://fcm.googleapis.com/fcm/send/gone', new PushTokenRejected('answered 410: Gone'));
    Log::spy();

    pushToBrowser($notice->id, $user);

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message): bool => str_contains($message, "notice {$notice->id}") && str_contains($message, '410'))
        ->once();
});

it('lets the queue try again when the push service is down, keeping the subscription (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user, 'browser-1', 'https://fcm.googleapis.com/fcm/send/one');
    $notice = Push::notice($user);
    [, $browser] = Push::senders();
    $browser->failFor('https://fcm.googleapis.com/fcm/send/one', new PushDeliveryFailed('push service answered 503'));

    expect(fn () => pushToBrowser($notice->id, $user))->toThrow(PushDeliveryFailed::class);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('skips the browser quietly, and still pushes the phone, when the server has no browser push keys (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user);
    UserPushToken::create(['user_id' => $user->id, 'device_id' => 'phone-1', 'token' => 'phone-token']);
    $notice = Push::notice($user);
    [$phone, $browser] = Push::senders();
    $browser->failFor('https://fcm.googleapis.com/fcm/send/'.$user->id.'-browser-1', new PushNotConfigured('No VAPID keys.'));

    pushToBrowser($notice->id, $user);

    expect($phone->tokens())->toBe(['phone-token'])
        ->and(UserWebPushSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('on a guarded server pushes a browser only for donors holding a team contact (OUTBOUND_GUARD)', function (bool $teamContact, int $expected): void {
    config()->set('outbound.guard', true);
    config()->set('uat.emails', ['tester@example.org']);
    config()->set('uat.phones', []);
    $user = Push::donor();
    Push::subscription($user);
    Contact::factory()->create([
        'claiming_user_id' => $user->id,
        'kind' => 'EMAIL',
        'contact' => $teamContact ? 'tester@example.org' : 'stranger@example.org',
        'verified_at' => now(),
    ]);
    $notice = Push::notice($user);
    [, $browser] = Push::senders();

    pushToBrowser($notice->id, $user);

    expect($browser->sent)->toHaveCount($expected);
})->with(['a team contact' => [true, 1], 'a stranger' => [false, 0]]);

it('queues a push for a donor who has only a browser (R6.1)', function (): void {
    Queue::fake([DeliverNotificationPush::class]);
    NotificationType::query()->firstOrCreate(['code' => 'BLOOD_REQUEST_MATCH'], ['category' => NotificationCategory::Operational, 'description' => 'Match', 'active' => true]);
    $withBrowser = Push::donor();
    Push::subscription($withBrowser);
    $withNothing = Push::donor();

    app(NotificationService::class)->create(
        'BLOOD_REQUEST_MATCH',
        ['message' => 'Hello'],
        [new NotificationRecipient($withBrowser, AccountRole::Donor), new NotificationRecipient($withNothing, AccountRole::Donor)],
    );

    Queue::assertPushed(DeliverNotificationPush::class, 1);
    Queue::assertPushed(DeliverNotificationPush::class, fn (DeliverNotificationPush $job): bool => $job->userId === $withBrowser->id);
});

it('carries the notice id and a path, not an address, for the browser to open (R6.1)', function (): void {
    $message = new PushMessage(7, webUrl: '/donor/notifications');

    expect(json_decode($message->webPayload(), true)['url'])->toBe('/donor/notifications');
});
