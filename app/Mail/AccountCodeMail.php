<?php

namespace App\Mail;

use App\Models\User;
use App\Support\When;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * R1.9, R1.17: the 6-digit code an email address is sent when the donor asks from the app for a new password, in place
 * of the link the web sends. The code is in the message only, never in the subject, which a lock screen shows.
 */
class AccountCodeMail extends BrandedMail
{
    public function __construct(
        public readonly User $user,
        public readonly string $code,
        public readonly CarbonInterface $expiresAt,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->user->activation_pending ? 'Your code to set your Aima Ormoc password' : 'Your code to reset your Aima Ormoc password',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.account-code',
            with: [
                'firstPassword' => (bool) $this->user->activation_pending,
                'firstName' => $this->user->profile?->first_name,
                'code' => $this->code,
                'expires' => When::full($this->expiresAt),
            ],
        );
    }
}
