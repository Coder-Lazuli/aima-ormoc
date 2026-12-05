<?php

namespace App\Support;

/**
 * A long code for a list: its first eight characters and its last three, with the rest left out
 * ("7f3a9c21...c92"). Lists show this with the whole code in a tooltip; searching and copying still use
 * the whole code.
 */
class ShortCode
{
    public static function of(string $code): string
    {
        return mb_strlen($code) <= 15 ? $code : mb_substr($code, 0, 8).'...'.mb_substr($code, -3);
    }
}
