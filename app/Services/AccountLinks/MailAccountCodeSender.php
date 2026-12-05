<?php

namespace App\Services\AccountLinks;

use App\Enums\ContactKind;
use App\Mail\AccountCodeMail;
use App\Models\Contact;
use App\Models\User;
use App\Services\Sms\SmsSender;
use App\Services\Sms\SmsText;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Mail;

/**
 * Delivery of the code to where the contact is (R1.9, R1.17): a mobile number gets a text message through the SMS
 * sender, an email address a mail. A text carries no link, since carriers may filter one; the mail carries none either,
 * because the code is typed in the app. Sent at once, since the person is on the page waiting for it.
 */
class MailAccountCodeSender implements AccountCodeSender
{
    public function __construct(private readonly SmsSender $sms) {}

    public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
    {
        if ($contact->kind === ContactKind::Email) {
            Mail::to($contact->contact)->send(new AccountCodeMail($user, $code, $expiresAt));

            return;
        }

        $this->sms->send($contact->contact, SmsText::accountCode($code, $expiresAt, (bool) $user->activation_pending));
    }
}
