<?php

namespace App\Services\Sms;

use RuntimeException;

/**
 * The SMS gateway was reached, or tried, and the text message was not accepted. The message names the status and a
 * masked number only: never the text (it may hold a code or a link), the number in full, or the key.
 */
class SmsDeliveryFailed extends RuntimeException
{
    public static function refused(string $to, int $status, string $reason): self
    {
        return new self('The SMS gateway refused the message to '.self::masked($to)." (HTTP {$status})".($reason !== '' ? ": {$reason}" : '.'));
    }

    public static function unreachable(string $to, \Throwable $previous): self
    {
        return new self('The SMS gateway could not be reached for the message to '.self::masked($to).'.', 0, $previous);
    }

    public static function badNumber(string $to): self
    {
        return new self('The SMS gateway takes a Philippine mobile number as +639 and nine digits: '.self::masked($to).' is not one.');
    }

    private static function masked(string $to): string
    {
        return '***'.substr($to, -4);
    }
}
