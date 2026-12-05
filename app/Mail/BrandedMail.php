<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

/**
 * Every system email carries the system's mark in its header, embedded in the message itself so it shows without
 * the application being reachable from the reader's network. The header component (resources/views/vendor/mail)
 * refers to it as cid:aima-mark. When MAIL_EMBED_LOGO is off (config/mail.php) the mark is neither embedded nor
 * referred to: the header shows the name alone, and the email carries no attachment.
 */
abstract class BrandedMail extends Mailable
{
    public function __construct()
    {
        if (! config('mail.embed_logo')) {
            return;
        }

        $this->withSymfonyMessage(fn (Email $message) => $message->embedFromPath(
            public_path('images/brand/aima-logo-160.png'),
            'aima-mark',
            'image/png',
        ));
    }
}
