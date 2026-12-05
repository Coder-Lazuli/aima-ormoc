<?php

namespace App\Mail;

use DateTimeInterface;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OtpMail extends BrandedMail
{
    public function __construct(
        public readonly string $code,
        public readonly DateTimeInterface $expiresAt,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Aima Ormoc verification code',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.otp',
            with: [
                'code' => $this->code,
                'expires' => $this->expiresAt->format('g:i A'),
            ],
        );
    }
}
