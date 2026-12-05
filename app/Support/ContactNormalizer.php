<?php

namespace App\Support;

use App\Enums\ContactKind;

/**
 * R1.16: one contact input that is either an email or a Philippine mobile
 * number; the kind is derived, never chosen. `public/js/app/contact-input.js`
 * mirrors these rules for instant feedback, but this class is authoritative.
 *
 * Mobile numbers are accepted as +639123456789, 639123456789, 09123456789 or
 * 9123456789 with any spaces, dashes, dots or brackets. They display as
 * `+63 912 345 6789` but are stored as `+639123456789` (E.164, as the seeded
 * contacts are), so one number can never exist twice as differently spaced
 * `contacts.contact` rows.
 */
final class ContactNormalizer
{
    /**
     * @return array{kind: ContactKind, value: string, display: string}|null null when the input is neither a valid email nor a valid PH mobile number
     */
    public static function parse(?string $input): ?array
    {
        $input = trim((string) $input);

        if ($input === '') {
            return null;
        }

        if (str_contains($input, '@')) {
            if (filter_var($input, FILTER_VALIDATE_EMAIL) === false) {
                return null;
            }

            $email = mb_strtolower($input);

            return ['kind' => ContactKind::Email, 'value' => $email, 'display' => $email];
        }

        $digits = preg_replace('/[\s\-().]/', '', $input) ?? '';

        $national = match (true) {
            str_starts_with($digits, '+63') => substr($digits, 3),
            str_starts_with($digits, '63') => substr($digits, 2),
            str_starts_with($digits, '0') => substr($digits, 1),
            default => $digits,
        };

        if (preg_match('/^9\d{9}$/', $national) !== 1) {
            return null;
        }

        return [
            'kind' => ContactKind::PhoneNumber,
            'value' => '+63'.$national,
            'display' => '+63 '.substr($national, 0, 3).' '.substr($national, 3, 3).' '.substr($national, 6),
        ];
    }

    /**
     * The value to look up or store: normalized when valid, otherwise the
     * trimmed input unchanged.
     */
    public static function canonical(?string $input): string
    {
        return self::parse($input)['value'] ?? trim((string) $input);
    }
}
