<?php

namespace App\Services\Sms;

/**
 * Delivery seam for text messages, the same idea as App\Services\Otp\OtpSender: the code that has something to
 * say to a mobile number never talks to a provider directly, so delivery stays swappable and testable.
 */
interface SmsSender
{
    /**
     * Send `$message` to the mobile number `$to`, in the stored form (+639171234567).
     *
     * @throws SmsNotConfigured when the system has no way to deliver text messages
     */
    public function send(string $to, string $message): void;
}
