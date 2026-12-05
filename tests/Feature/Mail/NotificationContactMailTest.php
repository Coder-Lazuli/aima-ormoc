<?php

use App\Enums\NotificationCategory;
use App\Mail\NotificationContactMail;
use App\Models\Notification;
use App\Models\NotificationType;

function mailDeliveryType(): NotificationType
{
    return NotificationType::updateOrCreate(
        ['code' => 'DEVICE_TRUSTED'],
        [
            'category' => NotificationCategory::Security,
            'description' => 'A new device was trusted on the account.',
            'active' => true,
        ],
    );
}

function mailDeliveryNotification(NotificationType $type): Notification
{
    return Notification::create([
        'type' => $type->id,
        'notification' => ['message' => 'A new device was trusted.'],
        'created_at' => now(),
    ]);
}

it('renders the notification message and type description', function (): void {
    $type = mailDeliveryType();
    $notification = mailDeliveryNotification($type);
    $mail = new NotificationContactMail($type, $notification);

    expect($mail->envelope()->subject)->toBe('Device trusted');
    $mail->assertSeeInHtml('A new device was trusted.')
        ->assertSeeInHtml('A new device was trusted on the account.')
        ->assertSeeInText('A new device was trusted.')
        ->assertSeeInText('A new device was trusted on the account.');
});
