<?php

namespace App\Support;

/**
 * How a stored code reads on screen: "RETURNED_UNOPENED" as "Returned unopened". Sentence case, spaces for
 * underscores, and the few acronyms that stay capitals ("CPDA_1" is "CPDA-1"). A value with its own enum label
 * uses that; this is for codes that have none.
 */
final class Label
{
    /** Words that keep their capitals. */
    private const ACRONYMS = ['ABO', 'ACD', 'AS', 'BSF', 'CPD', 'CPDA', 'DIN', 'HIV', 'ID', 'OTP', 'QR', 'RBC', 'SAGM', 'SMS'];

    /** A stored code with an underscore, such as UNITS_ON_SITE. Names and serial numbers never look like this. */
    public static function isCode(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Z0-9]+(_[A-Z0-9]+)+$/', $value) === 1;
    }

    /** The code as a sentence; any other text is returned as it came. */
    public static function of(?string $code): ?string
    {
        if ($code === null || ! preg_match('/^[A-Z0-9]+(_[A-Z0-9]+)*$/', $code)) {
            return $code;
        }

        $out = '';
        $previous = '';

        foreach (explode('_', $code) as $i => $word) {
            // A number after an acronym is part of its name: CPDA-1, AS-3.
            if (ctype_digit($word) && in_array($previous, self::ACRONYMS, true)) {
                $out .= '-'.$word;
            } else {
                $text = in_array($word, self::ACRONYMS, true) ? $word : strtolower($word);
                $out .= ($i === 0 ? ucfirst($text) : ' '.$text);
            }

            $previous = $word;
        }

        return $out;
    }

    /** The reading a search for it should match: "returned unopened" finds RETURNED_UNOPENED. */
    public static function toCode(string $search): string
    {
        return str_replace(' ', '_', trim($search));
    }
}
