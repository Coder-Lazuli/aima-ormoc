<?php

namespace App\Support;

/**
 * R3.2 — the deterministic form of a facility's display name that is unique
 * across verified and unverified facilities alike.
 *
 * Deliberately conservative: case, accents, punctuation and spacing are
 * ignored and "&" reads as "and", and nothing else. Words such as "hospital"
 * or "medical center" are NOT dropped, because "Ormoc District Hospital" and
 * "Ormoc District Medical Center" are different places and must both be
 * allowed. Close-but-different spellings are the fuzzy matcher's job; this is
 * only the backstop for names that are the same name typed differently.
 */
final class FacilityNameKey
{
    public static function for(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = str_replace('&', ' and ', $name);

        // Fold accents to their base letters where the platform can.
        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $name = $folded !== false && $folded !== '' ? $folded : $name;

        $name = preg_replace('/[^a-z0-9]+/', ' ', $name) ?? $name;

        return trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    }
}
