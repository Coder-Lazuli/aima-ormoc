<?php

namespace App\Services\AccountLinks;

use App\Enums\ContactKind;
use App\Mail\AccountLinkMail;
use App\Models\Contact;
use App\Models\User;
use App\Services\Sms\SmsSender;
use App\Services\Sms\SmsText;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Mail;

/**
 * Delivery to where the contact is (R1.17): an email contact gets a mail, a phone contact a text message through
 * the SMS sender, which refuses in production while there is no provider, so a live link is never left in a log
 * and the caller sees the send fail. Sent at once: the person is waiting for it, so it does not depend on a queue
 * worker.
 */
class MailAccountLinkSender implements AccountLinkSender
{
    public function __construct(private readonly SmsSender $sms) {}

    public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
    {
        if ($contact->kind !== ContactKind::Email) {
            $this->sms->send($contact->contact, SmsText::accountLink($url, $expiresAt, (bool) $user->activation_pending));

            return;
        }

        Mail::to($contact->contact)->send(new AccountLinkMail($user, $url, $expiresAt));
    }
}
