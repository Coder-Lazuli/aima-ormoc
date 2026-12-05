<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Jobs\DeliverNotificationContact;
use App\Mail\NotificationContactMail;
use App\Mail\SmsPreviewMail;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\User;
use App\Services\Notifications\NoticeDelivery;
use App\Services\Notifications\NotificationService;
use App\Services\Sms\MailSmsSender;
use App\Services\Sms\SmsNotConfigured;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\Mail;

function deliveryUser(): User
{
    return User::factory()->create([
        'profile_id' => Profile::factory()->create()->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
    ]);
}

function deliveryType(string $code, NotificationCategory $category, bool $active = true): NotificationType
{
    return NotificationType::create([
        'code' => $code,
        'category' => $category,
        'description' => 'A delivery test notification.',
        'active' => $active,
    ]);
}

function deliveryNotification(
    NotificationType $type,
    User $user,
    AccountRole $role = AccountRole::Donor,
): Notification {
    $notification = Notification::create([
        'type' => $type->id,
        'notification' => ['message' => 'Delivery test'],
        'created_at' => now(),
    ]);

    NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => $role,
    ]);

    return $notification;
}

it('is configured to wait for the creating transaction to commit', function (): void {
    $job = new DeliverNotificationContact(1, 1);

    expect($job->afterCommit)->toBeTrue()
        ->and($job->backoff()[0])->toBeBetween(8, 12)
        ->and($job->backoff()[1])->toBeBetween(48, 72);
});

/** Runs the job as the queue would, with the SMS stand-in that emails the text message. */
function deliverTo(Notification $notification, User $user): void
{
    app()->instance(SmsSender::class, new MailSmsSender);
    (new DeliverNotificationContact($notification->id, $user->id))->handle(app(NotificationService::class), app(NoticeDelivery::class));
}

/** A verified and a switched-off email and phone, a released contact and an unverified one. */
function deliveryMixedContacts(User $user): void
{
    foreach ([
        ['eligible@example.com', 'EMAIL', true, true, true],
        ['disabled@example.com', 'EMAIL', true, false, true],
        ['released@example.com', 'EMAIL', true, true, false],
        ['unverified@example.com', 'EMAIL', false, true, true],
        ['+639171234567', 'PHONE_NUMBER', true, true, true],
        ['+639181234567', 'PHONE_NUMBER', true, false, true],
    ] as [$value, $kind, $verified, $notify, $claimed]) {
        Contact::create([
            'contact' => $value,
            'kind' => $kind,
            'claiming_user_id' => $claimed ? $user->id : null,
            'user_claimed_at' => $claimed ? now() : null,
            'verified_at' => $verified ? now() : null,
            'notify' => $notify,
            'created_at' => now(),
        ]);
    }
}

it('sends an operational notice only to verified notify-enabled contacts: email by mail, a phone by text message (R6.1)', function (): void {
    Mail::fake();
    $type = deliveryType('DELIVERY_OPERATIONAL', NotificationCategory::Operational);
    $user = deliveryUser();
    deliveryMixedContacts($user);
    $notification = deliveryNotification($type, $user);
    deliverTo($notification, $user);

    Mail::assertSent(NotificationContactMail::class, fn ($mail): bool => $mail->hasTo('eligible@example.com'));
    Mail::assertSent(SmsPreviewMail::class, fn (SmsPreviewMail $mail): bool => $mail->hasTo('639171234567@sms.invalid') && str_contains($mail->message, 'Delivery test'));
    Mail::assertSentCount(2);
});

it('sends a security notice to every verified contact whatever its notify switch says (R6.1)', function (): void {
    Mail::fake();
    $type = deliveryType('DELIVERY_SECURITY', NotificationCategory::Security);
    $user = deliveryUser();
    deliveryMixedContacts($user);
    $notification = deliveryNotification($type, $user);
    deliverTo($notification, $user);

    Mail::assertSent(NotificationContactMail::class, fn ($mail): bool => $mail->hasTo('eligible@example.com'));
    Mail::assertSent(NotificationContactMail::class, fn ($mail): bool => $mail->hasTo('disabled@example.com'));
    Mail::assertNotSent(NotificationContactMail::class, fn ($mail): bool => $mail->hasTo('unverified@example.com') || $mail->hasTo('released@example.com'));
    Mail::assertSent(SmsPreviewMail::class, fn (SmsPreviewMail $mail): bool => $mail->hasTo('639181234567@sms.invalid'));
    Mail::assertSentCount(4);
});

it('skips a phone contact, without failing, while the system has no way to send text messages (R6.1)', function (): void {
    Mail::fake();
    $type = deliveryType('DELIVERY_SECURITY', NotificationCategory::Security);
    $user = deliveryUser();
    foreach (['mail@example.com' => 'EMAIL', '+639171234567' => 'PHONE_NUMBER'] as $value => $kind) {
        Contact::create([
            'contact' => $value, 'kind' => $kind, 'claiming_user_id' => $user->id, 'user_claimed_at' => now(),
            'verified_at' => now(), 'notify' => true, 'created_at' => now(),
        ]);
    }
    $notification = deliveryNotification($type, $user);
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function send(string $to, string $message): void
        {
            throw SmsNotConfigured::inProduction('test');
        }
    });

    (new DeliverNotificationContact($notification->id, $user->id))->handle(app(NotificationService::class), app(NoticeDelivery::class));

    Mail::assertSent(NotificationContactMail::class, fn ($mail): bool => $mail->hasTo('mail@example.com'));
    Mail::assertSentCount(1);
});

it('does not send operational notifications for staff audiences', function (): void {
    Mail::fake();
    $type = deliveryType('DELIVERY_OPERATIONAL', NotificationCategory::Operational);
    $user = deliveryUser();
    Contact::create([
        'contact' => 'staff@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'notify' => true,
        'created_at' => now(),
    ]);
    $notification = deliveryNotification($type, $user, AccountRole::BloodBankStaff);
    deliverTo($notification, $user);

    Mail::assertNothingSent();
});

it('does not send when the notification type is inactive at execution time', function (): void {
    Mail::fake();
    $type = deliveryType('DELIVERY_INACTIVE', NotificationCategory::Security);
    $user = deliveryUser();
    $notification = deliveryNotification($type, $user);
    $type->update(['active' => false]);
    deliverTo($notification, $user);

    Mail::assertNothingSent();
});
