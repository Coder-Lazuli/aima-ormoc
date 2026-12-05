<?php

namespace App\Support\Outbound;

use App\Enums\ContactKind;
use App\Models\Contact;
use App\Models\User;
use App\Support\ContactNormalizer;

/**
 * Whether the guard on what leaves a non-production server is on, and the two questions it asks (config/outbound.php):
 * can this address receive mail at all, and is this number one of the team's own.
 */
final class OutboundGuard
{
    /** On only when switched on, and never in production. */
    public static function active(): bool
    {
        return (bool) config('outbound.guard') && ! app()->isProduction();
    }

    /** An address on a reserved domain (or a subdomain of one), which cannot receive mail. */
    public static function isReservedEmail(string $address): bool
    {
        $at = strrpos($address, '@');

        if ($at === false) {
            return false;
        }

        $domain = mb_strtolower(substr($address, $at + 1));

        foreach ((array) config('outbound.reserved_domains') as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.'.$reserved)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A donor who holds one of the team's own contacts (a verified email in UAT_EMAILS or number in UAT_PHONES): the only
     * donors a guarded server pushes to (R6.1), as it texts only the team's numbers. Emails compare without case.
     */
    public static function mayPush(User $user): bool
    {
        $emails = array_map(fn (mixed $email): string => mb_strtolower(trim((string) $email)), (array) config('uat.emails'));

        return $user->contacts()->whereNotNull('verified_at')->get()->contains(
            fn (Contact $contact): bool => $contact->kind === ContactKind::Email
                ? in_array(mb_strtolower(trim($contact->contact)), $emails, true)
                : self::mayText($contact->contact),
        );
    }

    /**
     * One of the team's own numbers (UAT_PHONES): the only ones a guarded server texts. Both sides are read the way the
     * app reads any typed number (ContactNormalizer), so `+639171234567`, `09171234567`, `9171234567` and a spaced form
     * are the same number, in the setting and in the number being texted.
     */
    public static function mayText(string $number): bool
    {
        $team = array_map(fn (mixed $phone): string => ContactNormalizer::canonical((string) $phone), (array) config('uat.phones'));

        return in_array(ContactNormalizer::canonical($number), $team, true);
    }
}
