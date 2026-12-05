<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A name suffix is a *generational* one only, stored in a single spelling as a
 * Roman numeral from I to C (1 to 100), or not at all. Professional and
 * honorific suffixes (MD, PhD, Esq., ...) are not part of a person's identity
 * here and are rejected, not stored.
 *
 * Recognised spellings: Sr./Senior and 1st/first/1 → I, Jr./Junior and
 * 2nd/second/2 → II, and any other number from 3 to 100 written as a numeral
 * (7), an ordinal (7th) or a Roman numeral (VII); ordinal words are accepted
 * up to tenth. Dots, commas, spaces and letter case are ignored.
 *
 * `public/js/app/name-suffix.js` mirrors these rules for instant feedback in
 * the browser; this class is authoritative and is applied wherever a profile's
 * suffix is written or compared.
 */
final class NameSuffix
{
    public const MAX = 100;

    private const ORDINAL_WORDS = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10];

    /**
     * The canonical Roman numeral, or null when the input is blank or is not a
     * generational suffix. Use isValid() to tell those two apart.
     */
    public static function parse(?string $suffix): ?string
    {
        $key = strtolower((string) preg_replace('/[\s.,]+/', '', trim((string) $suffix)));

        if ($key === '') {
            return null;
        }

        $number = match (true) {
            $key === 'sr', $key === 'senior' => 1,
            $key === 'jr', $key === 'junior' => 2,
            isset(self::ORDINAL_WORDS[$key]) => self::ORDINAL_WORDS[$key],
            preg_match('/^(\d{1,3})(st|nd|rd|th)?$/', $key, $m) === 1 => (int) $m[1],
            default => self::fromRoman(strtoupper($key)),
        };

        return $number !== null && $number >= 1 && $number <= self::MAX ? self::toRoman($number) : null;
    }

    /**
     * Blank is valid (most people have no suffix); anything else must be recognised.
     */
    public static function isValid(?string $suffix): bool
    {
        return trim((string) $suffix) === '' || self::parse($suffix) !== null;
    }

    /**
     * The suffix in its canonical form, or null when it is blank.
     *
     * @throws InvalidArgumentException when it is not a generational suffix
     */
    public static function normalize(?string $suffix): ?string
    {
        if (trim((string) $suffix) === '') {
            return null;
        }

        return self::parse($suffix)
            ?? throw new InvalidArgumentException("\"{$suffix}\" is not a generational suffix (Jr., Sr., II, III, ... up to C).");
    }

    public static function message(): string
    {
        return 'The suffix must be a generational one, such as Jr., Sr., II, III or IV (up to C). Leave it blank otherwise.';
    }

    private static function toRoman(int $number): string
    {
        $roman = '';

        foreach (['C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $symbol => $value) {
            while ($number >= $value) {
                $roman .= $symbol;
                $number -= $value;
            }
        }

        return $roman;
    }

    /**
     * A well-formed Roman numeral up to C, as a number; null when malformed.
     */
    private static function fromRoman(string $roman): ?int
    {
        if (preg_match('/^C?(XC|XL|L?X{0,3})(IX|IV|V?I{0,3})$/', $roman) !== 1) {
            return null;
        }

        $values = ['C' => 100, 'L' => 50, 'X' => 10, 'V' => 5, 'I' => 1];
        $total = 0;

        foreach (str_split($roman) as $i => $char) {
            $next = isset($roman[$i + 1]) ? $values[$roman[$i + 1]] : 0;
            $total += $values[$char] < $next ? -$values[$char] : $values[$char];
        }

        return $total;
    }
}
