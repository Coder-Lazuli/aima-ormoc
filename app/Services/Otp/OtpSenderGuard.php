<?php

namespace App\Services\Otp;

use RuntimeException;

/**
 * R1.3: a sign-in code must reach the person. In production the application refuses to start when codes would only be
 * written to the log, which would let sign-in appear to work while nobody could ever receive a code.
 */
final class OtpSenderGuard
{
    public static function assertDeliversCodes(string $environment, string $sender, string $mailer): void
    {
        if ($environment !== 'production') {
            return;
        }

        if ($sender === 'log') {
            throw new RuntimeException('OTP_SENDER is "log" in production: sign-in codes would only be written to the log. Set OTP_SENDER=mail and a real MAIL_MAILER.');
        }

        if ($sender === 'mail' && in_array($mailer, ['log', 'array'], true)) {
            throw new RuntimeException("MAIL_MAILER is \"{$mailer}\" in production: emailed sign-in codes would never leave the server. Set a real mailer.");
        }
    }
}
