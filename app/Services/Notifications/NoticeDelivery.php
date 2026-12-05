<?php

namespace App\Services\Notifications;

use App\Enums\ContactKind;
use App\Mail\NotificationContactMail;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Services\Sms\SmsNotConfigured;
use App\Services\Sms\SmsSender;
use App\Services\Sms\SmsText;
use Illuminate\Support\Facades\Mail;

/**
 * R6.1: delivers one notice to one contact, as an email or, for a phone, a text message. Used by the two jobs
 * that deliver notices, so a notice reads and travels the same way whichever one sends it.
 */
class NoticeDelivery
{
    public function __construct(private readonly SmsSender $sms) {}

    /**
     * @return bool false when the contact could not be reached because the system has no way to send text messages
     *              (a phone contact in production, for now): skipped, as phones were before, not a failure.
     */
    public function send(Contact $contact, NotificationType $type, Notification $notification): bool
    {
        if ($contact->kind === ContactKind::Email) {
            Mail::to($contact->contact)->send(new NotificationContactMail($type, $notification));

            return true;
        }

        try {
            $this->sms->send($contact->contact, SmsText::notice($type, $notification));
        } catch (SmsNotConfigured) {
            return false;
        }

        return true;
    }
}
