<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A text message as an email (App\Services\Sms\MailSmsSender): plain text and unbranded, the body is the message
 * itself, so its length reads as it would on a phone.
 */
class SmsPreviewMail extends Mailable
{
    public function __construct(
        public readonly string $number,
        public readonly string $message,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "SMS to {$this->number}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.sms-preview', with: ['body' => $this->message]);
    }
}
