<?php

namespace App\Services\AccountLinks;

use App\Enums\ContactKind;
use App\Models\Contact;
use App\Support\ContactNormalizer;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * R1.9, R1.17 — "send me a link to set a new password", asked from outside any sign-in: an email contact is sent the
 * link, and a mobile number a 6-digit code, since carriers may filter a link in a text. When the app asks, an email
 * contact is sent a code too, since the app has no page to open a link in. This is the only place a code is sent. One
 * place for the web's public request page and the donor API, so both answer and limit alike.
 *
 * The caller always answers the same, whether or not an account matched, a link or a code went out, or the limits
 * stopped it: nothing here says which, so the page cannot be used to find out who has an account.
 */
class AccountLinkRequestService
{
    public function __construct(private readonly AccountLinkService $links) {}

    /**
     * @param  string  $client  who is asking (their address), so one client cannot probe many contacts
     * @param  bool  $byCode  the app asks: an email address is sent a code to type in the app instead of the link the web sends
     */
    public function request(string $contactInput, string $client, bool $byCode = false): void
    {
        $canonical = ContactNormalizer::canonical($contactInput);

        // Per address (so one inbox is not flooded) and per client (so one client cannot probe many addresses); both
        // count whether or not an account exists.
        $allowed = RateLimiter::attempt('account-link:contact:'.sha1($canonical), 3, fn () => true, 3600)
            && RateLimiter::attempt('account-link:ip:'.$client, 10, fn () => true, 3600);

        if ($allowed) {
            $this->sendFor($canonical, $byCode);
        }
    }

    private function sendFor(string $canonical, bool $byCode): void
    {
        $contact = Contact::query()->where('contact', $canonical)->whereNotNull('claiming_user_id')->first();
        $user = $contact?->user;

        // Only to a contact a link may go to (R1.21): an unproven one never reaches a person who has a verified one.
        if ($contact === null || $user === null || ! $this->links->isEligible($user, $contact)) {
            return;
        }

        try {
            if ($byCode || $contact->kind === ContactKind::PhoneNumber) {
                $this->links->sendCode($user, $contact);
            } else {
                $this->links->send($user, $contact);
            }
        } catch (Throwable $exception) {
            // A delivery problem must look the same as success from outside.
            report($exception);
        }
    }
}
