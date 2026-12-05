<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * R1.17 — an account link that can no longer be used: unknown, expired, already used, replaced, or its account
 * can no longer sign in. Its own type so the page can tell it from a real failure while finishing the link, which
 * must never be shown to the person as an expired link.
 */
class InvalidAccountLink extends RuntimeException
{
    public static function noLongerValid(): self
    {
        return new self('This link is no longer valid.');
    }
}
