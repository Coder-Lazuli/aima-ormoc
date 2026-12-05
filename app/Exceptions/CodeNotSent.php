<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A one-time code could not be delivered (the mail server or the SMS provider is down). It is a ValidationException so every
 * screen that already reports a refused code reports this one the same way, in the same words.
 */
class CodeNotSent extends ValidationException
{
    public const MESSAGE = 'We could not send the code. Please try again shortly.';

    public static function because(Throwable $cause, string $key = 'otp'): self
    {
        report($cause);

        return self::withMessages([$key => self::MESSAGE]);
    }
}
