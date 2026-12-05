<?php

namespace App\Services\Sms;

use App\Mail\SmsPreviewMail;
use App\Support\ContactNormalizer;
use Illuminate\Support\Facades\Mail;

/**
 * The stand-in for a phone in development: the text message is emailed, so it shows in the Mailpit
 * inbox exactly as it would read on the phone. It goes to an address that cannot exist (`.invalid`), made from the
 * number, so it can never reach a real inbox. It refuses to run in production.
 */
class MailSmsSender implements SmsSender
{
    public function send(string $to, string $message): void
    {
        if (app()->isProduction()) {
            throw SmsNotConfigured::inProduction('mail');
        }

        $display = ContactNormalizer::parse($to)['display'] ?? $to;

        Mail::to(preg_replace('/\D/', '', $to).'@sms.invalid')->send(new SmsPreviewMail($display, $message));
    }
}
