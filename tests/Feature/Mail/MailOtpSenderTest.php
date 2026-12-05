<?php

use App\Enums\ContactKind;
use App\Mail\OtpMail;
use App\Mail\SmsPreviewMail;
use App\Models\Contact;
use App\Services\Otp\MailOtpSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\MailSmsSender;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

function otpMailContact(string $value, ContactKind $kind): Contact
{
    return new Contact(['contact' => $value, 'kind' => $kind]);
}

it('mails the code to an email contact', function (): void {
    Mail::fake();
    (new MailOtpSender(new LogSmsSender))->send(otpMailContact('donor@example.com', ContactKind::Email), '123456', now()->addMinutes(5));

    Mail::assertSent(OtpMail::class, function (OtpMail $mail): bool {
        return $mail->hasTo('donor@example.com')
            && $mail->assertSeeInHtml('123456')
                ->assertSeeInText('123456');
    });
});

it('sends the code to a phone contact as a text message, not as a mail (R1.6)', function (): void {
    Mail::fake();
    (new MailOtpSender(new MailSmsSender))->send(otpMailContact('+639171234567', ContactKind::PhoneNumber), '123456', now()->addMinutes(5));

    Mail::assertNotSent(OtpMail::class);
    Mail::assertSent(SmsPreviewMail::class, fn (SmsPreviewMail $mail): bool => $mail->hasTo('639171234567@sms.invalid')
        && str_contains($mail->message, '123456'));
});

it('logs the text message with the code when the SMS sender is the log', function (): void {
    Mail::fake();
    Log::spy();
    (new MailOtpSender(new LogSmsSender))->send(otpMailContact('+639171234567', ContactKind::PhoneNumber), '123456', now()->addMinutes(5));

    Mail::assertNothingSent();
    Log::shouldHaveReceived('info')->withArgs(fn (string $message): bool => str_contains($message, '123456') && str_contains($message, '+639171234567'));
});
