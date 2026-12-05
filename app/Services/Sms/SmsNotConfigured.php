<?php

namespace App\Services\Sms;

use RuntimeException;

/**
 * There is no way to deliver a text message here: a stand-in (log, mail) must not run in production, where a code or
 * link would be left in a log or shown as sent without reaching anyone, or the gateway's settings are missing.
 */
class SmsNotConfigured extends RuntimeException
{
    public static function inProduction(string $sender): self
    {
        return new self("The $sender SMS sender must not be used in production: set SMS_SENDER to a sender that delivers.");
    }

    public static function missingCredentials(): self
    {
        return new self('The SMS gateway is not set up: SMS_GATE_URL, SMS_GATE_USERNAME and SMS_GATE_PASSWORD are all needed.');
    }
}
