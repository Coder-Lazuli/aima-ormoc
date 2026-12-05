<?php

/*
 * R1.6, R1.9, R1.17 — outside production a sign-in code, an activation or reset link and a password-reset code are also
 * written to the OTP log, so a slow or lost email or text does not stop a tester. Written before delivery, and never in
 * production.
 */

use App\Models\Contact;
use App\Models\User;
use App\Services\AccountLinks\AccountCodeSender;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\AccountLinks\LogFallbackAccountCodeSender;
use App\Services\AccountLinks\LogFallbackAccountLinkSender;
use App\Services\AccountLinks\MailAccountCodeSender;
use App\Services\AccountLinks\MailAccountLinkSender;
use App\Services\Otp\LogFallbackOtpSender;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\MailOtpSender;
use App\Services\Otp\OtpSender;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

it('writes the code to the OTP log before delivering it, so it is there even when delivery fails (R1.6)', function (): void {
    $failing = new class implements OtpSender
    {
        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            throw new RuntimeException('The mail server did not answer.');
        }
    };

    Log::shouldReceive('channel')->once()->with('otp')->andReturnSelf();
    Log::shouldReceive('info')->once()->withArgs(fn (string $line): bool => str_contains($line, 'OTP 123456 for EMAIL tester@example.org'));

    $contact = new Contact(['contact' => 'tester@example.org', 'kind' => 'EMAIL']);

    expect(fn () => (new LogFallbackOtpSender($failing))->send($contact, '123456', now()->addMinutes(5)))
        ->toThrow(RuntimeException::class, 'did not answer');
});

it('adds the fallback to an emailed code outside production, and never in production or when switched off (R1.6)', function (): void {
    config(['otp.sender' => 'mail', 'otp.log_fallback' => true]);
    expect(app(OtpSender::class))->toBeInstanceOf(LogFallbackOtpSender::class);

    config(['otp.log_fallback' => false]);
    expect(app(OtpSender::class))->toBeInstanceOf(MailOtpSender::class);

    config(['otp.log_fallback' => true]);
    $original = app()['env'];
    app()['env'] = 'production';

    try {
        expect(app(OtpSender::class))->toBeInstanceOf(MailOtpSender::class);
    } finally {
        app()['env'] = $original;
    }

    // The log sender already writes the code, so it is not wrapped a second time.
    config(['otp.sender' => 'log']);
    expect(app(OtpSender::class))->toBeInstanceOf(LogOtpSender::class);
});

it('writes an activation link to the OTP log before delivering it, so it is there even when delivery fails (R1.17)', function (): void {
    $failing = new class implements AccountLinkSender
    {
        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            throw new RuntimeException('The mail server did not answer.');
        }
    };

    Log::shouldReceive('channel')->once()->with('otp')->andReturnSelf();
    Log::shouldReceive('info')->once()->withArgs(fn (string $line): bool => str_contains($line, 'Account link for EMAIL tester@example.org') && str_contains($line, 'https://example.org/activate/abc'));

    $contact = new Contact(['contact' => 'tester@example.org', 'kind' => 'EMAIL']);

    expect(fn () => (new LogFallbackAccountLinkSender($failing))->send(new User, $contact, 'https://example.org/activate/abc', now()->addHour()))
        ->toThrow(RuntimeException::class, 'did not answer');
});

it('writes a password-reset code to the OTP log before delivering it, so it is there even when delivery fails (R1.9)', function (): void {
    $failing = new class implements AccountCodeSender
    {
        public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
        {
            throw new RuntimeException('The text gateway did not answer.');
        }
    };

    Log::shouldReceive('channel')->once()->with('otp')->andReturnSelf();
    Log::shouldReceive('info')->once()->withArgs(fn (string $line): bool => str_contains($line, 'Account code 654321 for +639171234567'));

    $contact = new Contact(['contact' => '+639171234567', 'kind' => 'PHONE_NUMBER']);

    expect(fn () => (new LogFallbackAccountCodeSender($failing))->send(new User, $contact, '654321', now()->addMinutes(15)))
        ->toThrow(RuntimeException::class, 'did not answer');
});

it('adds the fallback to emailed links and codes outside production only, and not when switched off (R1.9, R1.17)', function (): void {
    config(['account-links.sender' => 'mail', 'otp.log_fallback' => true]);
    expect(app(AccountLinkSender::class))->toBeInstanceOf(LogFallbackAccountLinkSender::class)
        ->and(app(AccountCodeSender::class))->toBeInstanceOf(LogFallbackAccountCodeSender::class);

    config(['otp.log_fallback' => false]);
    expect(app(AccountLinkSender::class))->toBeInstanceOf(MailAccountLinkSender::class)
        ->and(app(AccountCodeSender::class))->toBeInstanceOf(MailAccountCodeSender::class);

    config(['otp.log_fallback' => true]);
    $original = app()['env'];
    app()['env'] = 'production';

    try {
        expect(app(AccountLinkSender::class))->toBeInstanceOf(MailAccountLinkSender::class)
            ->and(app(AccountCodeSender::class))->toBeInstanceOf(MailAccountCodeSender::class);
    } finally {
        app()['env'] = $original;
    }
});
