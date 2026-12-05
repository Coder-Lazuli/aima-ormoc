<?php

/*
 * R1.6 — every system email carries the system's logo inline, unless MAIL_EMBED_LOGO is off: some mail filters hold back
 * a first-time automated sender's message that carries an attachment, so a pilot server can send the header as text.
 */

use App\Mail\OtpMail;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/** The email the in-memory mailer was given. */
function sentOtpEmail(): Email
{
    Mail::to('tester@example.org')->send(new OtpMail('123456', now()->addMinutes(5)));

    return Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage();
}

it('embeds the logo in the header of a system email by default', function (): void {
    $email = sentOtpEmail();

    expect($email->getAttachments())->toHaveCount(1)
        ->and($email->getHtmlBody())->toContain('cid:aima-mark');
});

it('sends the header as the name alone, with no image and no attachment, when the logo is switched off', function (): void {
    config(['mail.embed_logo' => false]);

    $email = sentOtpEmail();

    expect($email->getAttachments())->toBeEmpty()
        ->and($email->getHtmlBody())->not->toContain('cid:aima-mark')
        ->and($email->getHtmlBody())->toContain('brand-name')
        ->and($email->getHtmlBody())->toContain('123456');
});
