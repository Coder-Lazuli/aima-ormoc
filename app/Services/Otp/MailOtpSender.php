<?php

namespace App\Services\Otp;

use App\Enums\ContactKind;
use App\Mail\OtpMail;
use App\Models\Contact;
use App\Services\Sms\SmsSender;
use App\Services\Sms\SmsText;
use DateTimeInterface;
use Illuminate\Support\Facades\Mail;

/**
 * Delivers the code to where the contact is: an email contact gets a mail, a phone contact a text message
 * through the SMS sender. Sent at once, since the person is waiting for it.
 */
class MailOtpSender implements OtpSender
{
    public function __construct(private readonly SmsSender $sms) {}

    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        if ($target->kind !== ContactKind::Email) {
            $this->sms->send($target->contact, SmsText::otp($code, $expiresAt));

            return;
        }

        Mail::to($target->contact)->send(new OtpMail($code, $expiresAt));
    }
}
