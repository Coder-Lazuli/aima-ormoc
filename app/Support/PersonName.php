<?php

namespace App\Support;

/**
 * R1.1, R3.8, R5.1 (drafted, B153, B166): the one spelling of a person's name that is typed as free text: a profile's last, first and
 * middle name, a personnel or physician name, a patient's name. Stray spaces are tidied and the letters are capitals, so the same
 * person is not two spellings and a name reads the same wherever it is shown. Facility, venue and drive names are not people's
 * and are left as typed. `public/js/app/name-case.js` mirrors this when a field is left; this stays the authority on the server.
 *
 * A person's name is kept in four parts, last, first, middle and a generational suffix (NameSuffix), and shown as a profile
 * shows it: first, middle, last, suffix.
 */
final class PersonName
{
    /** The name trimmed, with runs of spaces made one, in capitals; null stays null. */
    public static function normalize(?string $name): ?string
    {
        return $name === null ? null : mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /** The four parts as they are kept: capitals, tidied, a blank part null and a suffix in its one spelling. A suffix that is not generational is left to the caller's rule. */
    public static function parts(?string $last, ?string $first, ?string $middle = null, ?string $suffix = null): array
    {
        $blank = fn (?string $part): ?string => ($part = self::normalize($part)) === null || $part === '' ? null : $part;

        return [
            'last_name' => $blank($last),
            'first_name' => $blank($first),
            'middle_name' => $blank($middle),
            'suffix' => NameSuffix::isValid($suffix) ? NameSuffix::normalize($suffix) : $blank($suffix),
        ];
    }

    /** First, middle, last and suffix, as a profile's full name reads. */
    public static function display(?string $last, ?string $first, ?string $middle = null, ?string $suffix = null): string
    {
        $parts = self::parts($last, $first, $middle, $suffix);

        return trim(implode(' ', array_filter([$parts['first_name'], $parts['middle_name'], $parts['last_name'], $parts['suffix']])));
    }

    /**
     * What two spellings of one name have in common, to tell whether two entries are one person: the four parts lower-cased, so
     * "Juan  dela Cruz" and "JUAN Dela Cruz" are the same and a different suffix or middle name is not.
     */
    public static function key(?string $last, ?string $first, ?string $middle = null, ?string $suffix = null): string
    {
        $parts = self::parts($last, $first, $middle, $suffix);

        return mb_strtolower(implode('|', array_map(fn (?string $part): string => (string) $part, $parts)));
    }

    /**
     * A one-line name split into parts, for the places that only have a line (a seeded record, a name typed before the lists kept
     * parts): the last word is the last name, the first word the first name, anything between them the middle name. A line of one
     * word is a last name alone. Forms never use this; they ask for the parts.
     *
     * @return array{last_name: ?string, first_name: ?string, middle_name: ?string, suffix: ?string}
     */
    public static function fromLine(string $line): array
    {
        $words = array_values(array_filter(explode(' ', (string) self::normalize($line)), fn (string $word): bool => $word !== ''));

        if (count($words) <= 1) {
            return self::parts($words[0] ?? null, null);
        }

        $last = array_pop($words);
        $first = array_shift($words);

        return self::parts($last, $first, $words === [] ? null : implode(' ', $words));
    }
}
