<?php

use App\Enums\ContactKind;
use App\Mail\AccountLinkMail;
use App\Mail\OtpMail;
use App\Mail\SmsPreviewMail;
use App\Models\Contact;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\AccountLinks\LogAccountLinkSender;
use App\Services\AccountLinks\MailAccountLinkSender;
use App\Services\Auth\LoginChallengeService;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\MailOtpSender;
use App\Services\Otp\OtpSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\MailSmsSender;
use App\Services\Sms\SmsNotConfigured;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/*
| R1.17 / R1.9 / R1.6 — codes and account links reach people by email when the senders are set to `mail`.
*/

beforeEach(function (): void {
    Cache::flush();
});

function mailContact(string $value, ContactKind $kind = ContactKind::Email): Contact
{
    return new Contact(['contact' => $value, 'kind' => $kind]);
}

it('emails the link to an email contact and writes nothing to the log (R1.17)', function (): void {
    Mail::fake();
    Log::spy();
    $user = User::factory()->withAppAdmin()->create(['activation_pending' => true]);

    (new MailAccountLinkSender(new LogSmsSender))->send($user, mailContact('new.person@example.com'), 'http://localhost/account/reset/tok123', now()->addDay());

    Mail::assertSent(AccountLinkMail::class, fn (AccountLinkMail $mail): bool => $mail->hasTo('new.person@example.com')
        && $mail->assertSeeInHtml('http://localhost/account/reset/tok123')
        && $mail->assertSeeInText('http://localhost/account/reset/tok123'));
    Log::shouldNotHaveReceived('info');
});

it('sends the link to a phone contact as a text message, never as a mail, and refuses in production (R1.17)', function (): void {
    Mail::fake();
    $user = User::factory()->withAppAdmin()->create(['activation_pending' => true]);
    $phone = mailContact('+639171234567', ContactKind::PhoneNumber);
    $sender = new MailAccountLinkSender(new MailSmsSender);

    $sender->send($user, $phone, 'http://localhost/account/reset/tok123', now()->addDay());

    Mail::assertNotSent(AccountLinkMail::class);
    Mail::assertSent(SmsPreviewMail::class, fn (SmsPreviewMail $mail): bool => $mail->hasTo('639171234567@sms.invalid')
        && str_contains($mail->message, 'http://localhost/account/reset/tok123'));

    $original = app()['env'];
    app()['env'] = 'production';

    try {
        expect(fn () => $sender->send($user, $phone, 'http://localhost/account/reset/tok123', now()->addDay()))
            ->toThrow(SmsNotConfigured::class);
    } finally {
        app()['env'] = $original;
    }

    Mail::assertSentCount(1);
});

it('picks the sender named in the settings and refuses an unknown one (R1.6, R1.17)', function (): void {
    config(['otp.sender' => 'mail', 'account-links.sender' => 'mail', 'sms.sender' => 'mail']);
    expect(app(OtpSender::class))->toBeInstanceOf(MailOtpSender::class)
        ->and(app(AccountLinkSender::class))->toBeInstanceOf(MailAccountLinkSender::class)
        ->and(app(SmsSender::class))->toBeInstanceOf(MailSmsSender::class);

    config(['otp.sender' => 'log', 'account-links.sender' => 'log', 'sms.sender' => 'log']);
    expect(app(OtpSender::class))->toBeInstanceOf(LogOtpSender::class)
        ->and(app(AccountLinkSender::class))->toBeInstanceOf(LogAccountLinkSender::class)
        ->and(app(SmsSender::class))->toBeInstanceOf(LogSmsSender::class);

    config(['otp.sender' => 'carrier-pigeon']);
    expect(fn () => app(OtpSender::class))->toThrow(RuntimeException::class);

    config(['account-links.sender' => 'carrier-pigeon']);
    expect(fn () => app(AccountLinkSender::class))->toThrow(RuntimeException::class);

    config(['sms.sender' => 'carrier-pigeon']);
    expect(fn () => app(SmsSender::class))->toThrow(RuntimeException::class);
});

it('emails the reset link a person asks for on the request page to the contact they gave (R1.9)', function (): void {
    config(['account-links.sender' => 'mail']);
    Mail::fake();
    $user = User::factory()->withAppAdmin()->create(['password' => 'old-password-1', 'status' => 'VERIFIED', 'verified_at' => now(), 'require_pw_change' => false]);
    Contact::create(['contact' => 'real@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $this->post(route('account-link.request.submit'), ['contact' => 'real@example.com'])->assertOk();

    Mail::assertSent(AccountLinkMail::class, fn (AccountLinkMail $mail): bool => $mail->hasTo('real@example.com'));
});

it('emails the sign-in code of a new-device challenge to the login contact (R1.6)', function (): void {
    config(['otp.sender' => 'mail']);
    Mail::fake();
    $user = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED', 'verified_at' => now()]);
    $contact = Contact::create(['contact' => 'staff@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'created_at' => now()]);

    $code = app(LoginChallengeService::class)->issue($user, $contact, 'device-1');

    Mail::assertSent(OtpMail::class, fn (OtpMail $mail): bool => $mail->hasTo('staff@example.com') && $mail->code === $code);
});
