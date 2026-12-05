<?php

namespace App\Mail;

use App\Models\User;
use App\Support\When;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * R1.17: the single-use link for choosing a first password or resetting one.
 */
class AccountLinkMail extends BrandedMail
{
    public function __construct(
        public readonly User $user,
        public readonly string $url,
        public readonly CarbonInterface $expiresAt,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->user->activation_pending ? 'Set your Aima Ormoc password' : 'Reset your Aima Ormoc password',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.account-link',
            with: [
                'firstPassword' => (bool) $this->user->activation_pending,
                'firstName' => $this->user->profile?->first_name,
                'url' => $this->url,
                'expires' => When::full($this->expiresAt),
            ],
        );
    }
}
