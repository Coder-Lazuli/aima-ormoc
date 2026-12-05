<?php

use App\Services\Otp\OtpSenderGuard;

it('refuses to run in production with sign-in codes only written to the log (R1.3)', function (string $sender, string $mailer): void {
    expect(fn () => OtpSenderGuard::assertDeliversCodes('production', $sender, $mailer))
        ->toThrow(RuntimeException::class);
})->with([
    'sender is log' => ['log', 'smtp'],
    'mail sender on a log mailer' => ['mail', 'log'],
    'mail sender on the array mailer' => ['mail', 'array'],
]);

it('lets a real delivery path run in production and any path run elsewhere (R1.3)', function (string $environment, string $sender, string $mailer): void {
    OtpSenderGuard::assertDeliversCodes($environment, $sender, $mailer);

    expect(true)->toBeTrue();
})->with([
    'production with SMTP mail' => ['production', 'mail', 'smtp'],
    'local with the log' => ['local', 'log', 'log'],
    'testing with the array mailer' => ['testing', 'mail', 'array'],
]);
