<?php

namespace App\Mail;

use App\Models\Notification;
use App\Models\NotificationType;
use App\Support\Label;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class NotificationContactMail extends BrandedMail
{
    public function __construct(
        public readonly NotificationType $type,
        public readonly Notification $notification,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: Label::of($this->type->code),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.notification-contact',
            with: [
                'heading' => Label::of($this->type->code) ?? $this->type->code,
                'notificationType' => $this->type,
                'notificationMessage' => $this->message(),
                'donorHomeUrl' => $this->type->code === 'DONATION_ELIGIBLE' ? route('filament.donor.pages.home') : null,
            ],
        );
    }

    public function message(): ?string
    {
        $message = $this->notification->notification['message'] ?? null;

        return is_string($message) ? $message : null;
    }
}
