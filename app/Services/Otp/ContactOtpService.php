<?php

namespace App\Services\Otp;

use App\Exceptions\CodeNotSent;
use App\Models\Contact;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Owns the claim-OTP lifecycle stored on contacts.claim_otp/claim_otp_expiry/
 * otp_resend_count/failed_attempts, which is shared by the R1.3 ownership
 * check, the R1.4 conflict relay, and the R1.9 re-claim amnesty. The hourly
 * generation cap (R1.9-TAC3) is cache-backed rather than a contact column.
 */
class ContactOtpService
{
    public const DEFAULT_TTL_MINUTES = 5;

    public const MAX_FAILED_ATTEMPTS = 5;

    /**
     * R1.9-TAC3 — code generation is rate-limited per contact, so one contact
     * cannot be used to spray codes at whoever receives them.
     *
     * Five, not three: a lost or mistyped address costs the user a request, and
     * the R1.3-EX3 cooldown already blocks resending for the life of a code
     * (5 min), so three allowed little room to recover. Five is the top of the
     * usual 3–5 per hour band for password resets and matches the login
     * challenge's own cap (Login.php `rateLimit(5)`), so every OTP surface in
     * the system now carries the same number.
     */
    public const MAX_ISSUES_PER_HOUR = 5;

    /**
     * R1.4 — codes a staff member sends to settle a contact conflict draw on
     * their own allowance, per staff member per contact, instead of the shared
     * per-contact one above. The shared allowance can be used up by anyone who
     * can trigger a code for that contact (the claimant's own resend, the public
     * password reset), and that must not be able to lock staff out of settling
     * the conflict. Three an hour is enough to resend after each 5-minute code
     * while keeping one staff account from spraying a contact.
     */
    public const MAX_STAFF_ISSUES_PER_HOUR = 3;

    /**
     * Window matching MAX_ISSUES_PER_HOUR, in seconds.
     */
    private const ISSUE_WINDOW_SECONDS = 3600;

    /**
     * Issue a fresh code on the contact and return its plaintext value for
     * delivery. Refused while the previous code is still live (the resend
     * cooldown) and once the contact has spent its hourly allowance.
     */
    public function issue(Contact $contact, int $ttlMinutes = self::DEFAULT_TTL_MINUTES, ?int $staffId = null): string
    {
        // R1.3-EX3 cooldown. `claim_otp_expiry` *is* that cooldown — the column
        // is defined as "server can only send another otp after this expires"
        // (0002_01_01_000008_create_contacts_table.php), so the cooldown needs
        // no second clock and no duration separate from the code TTL.
        if ($contact->claim_otp_expiry !== null && $contact->claim_otp_expiry->isFuture()) {
            throw ValidationException::withMessages([
                'contact' => 'A code was already sent. Request a new one once it expires.',
            ]);
        }

        // R1.9-TAC3. Checked *after* the cooldown so a request the cooldown
        // refused — which sends nothing — does not spend an hourly slot.
        $limitKey = $staffId === null ? self::issueLimitKey($contact) : self::staffIssueLimitKey($contact, $staffId);
        $maxIssues = $staffId === null ? self::MAX_ISSUES_PER_HOUR : self::MAX_STAFF_ISSUES_PER_HOUR;

        if (RateLimiter::tooManyAttempts($limitKey, $maxIssues)) {
            throw ValidationException::withMessages([
                'contact' => ($staffId === null
                    ? 'Too many codes have been requested for this contact.'
                    : 'You have sent too many codes to this contact.').' Try again in '.RateLimiter::availableIn($limitKey).' seconds.',
            ]);
        }

        $code = (string) random_int(100000, 999999);

        $contact->forceFill([
            'claim_otp' => Hash::make($code),
            'claim_otp_expiry' => now()->addMinutes($ttlMinutes),
            'otp_resend_count' => ($contact->otp_resend_count ?? 0) + 1,
            'failed_attempts' => 0,
        ])->save();

        // After the write, so a failed save never costs the caller a slot.
        RateLimiter::hit($limitKey, self::ISSUE_WINDOW_SECONDS);

        return $code;
    }

    /**
     * Issue a code and deliver it. When delivery fails the code is taken back and the hourly slot
     * released, so the person is neither left waiting out a cooldown for a code that never left nor
     * charged for it.
     *
     * @throws ValidationException
     */
    public function issueAndSend(Contact $contact, OtpSender $sender, ?int $staffId = null): void
    {
        // The counters default to 0 in the table but may not be loaded, as issue() assumes.
        $before = [
            'claim_otp' => $contact->claim_otp,
            'claim_otp_expiry' => $contact->claim_otp_expiry,
            'otp_resend_count' => $contact->otp_resend_count ?? 0,
            'failed_attempts' => $contact->failed_attempts ?? 0,
        ];

        $code = $this->issue($contact, staffId: $staffId);

        try {
            $sender->send($contact, $code, $contact->claim_otp_expiry);
        } catch (Throwable $exception) {
            $contact->forceFill($before)->save();

            RateLimiter::decrement($staffId === null ? self::issueLimitKey($contact) : self::staffIssueLimitKey($contact, $staffId), self::ISSUE_WINDOW_SECONDS);

            throw CodeNotSent::because($exception, 'contact');
        }
    }

    /**
     * Verify a submitted code against the stored hash. Expired or locked-out
     * codes throw; a plain mismatch returns false after counting the attempt.
     */
    public function verify(Contact $contact, string $code): bool
    {
        if ($contact->claim_otp === null || $contact->claim_otp_expiry === null || $contact->claim_otp_expiry->isPast()) {
            throw ValidationException::withMessages([
                'otp' => 'The code has expired. Request a new one.',
            ]);
        }

        if (! Hash::check($code, $contact->claim_otp)) {
            $attempts = ($contact->failed_attempts ?? 0) + 1;

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $contact->forceFill([
                    'claim_otp' => null,
                    'claim_otp_expiry' => null,
                    'failed_attempts' => 0,
                ])->save();

                throw ValidationException::withMessages([
                    'otp' => 'Too many incorrect attempts. Request a new code.',
                ]);
            }

            $contact->forceFill(['failed_attempts' => $attempts])->save();

            return false;
        }

        $contact->forceFill(['failed_attempts' => 0])->save();

        return true;
    }

    /**
     * Per-contact limiter key. Used in pairs (check then hit), so it is built
     * in one place rather than spelled twice.
     *
     * ponytail: cache-backed, so a cache flush lets a few extra codes through.
     * That is the right trade for OTP issuance — a dedicated limiter table
     * would be a second source of truth for a limit the contact row cannot
     * carry anyway (R1.3-TAC1 fixes that row's four columns).
     */
    private static function issueLimitKey(Contact $contact): string
    {
        return 'contact-otp:issue:'.$contact->id;
    }

    private static function staffIssueLimitKey(Contact $contact, int $staffId): string
    {
        return 'contact-otp:issue:'.$contact->id.':staff:'.$staffId;
    }
}
