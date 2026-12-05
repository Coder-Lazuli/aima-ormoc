<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Enums\ContactKind;
use App\Enums\ProfileBlockStatus;
use App\Exceptions\CodeNotSent;
use App\Models\Contact;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Auth\CurrentPasswordCheck;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use App\Services\Otp\OtpSender;
use App\Support\ContactNormalizer;
use App\Support\RevokedContacts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R1.23 (B113): a person adds a contact to their own account, or verifies one they already hold, with a code sent to
 * it. Shared by the donor panel and the donor API.
 *
 * The contact is claimed only once the code is entered, and then as verified, so there is never a half-added one. The
 * code is kept on the server, in the cache and under the person's id, never in the page or the app: its hash would
 * otherwise travel to the browser, where six digits are cracked in a moment, and the proof would prove nothing.
 *
 * What is said about a contact that belongs to someone else is the same whatever its state (R7.x privacy). Sending a
 * code to a contact that is verified to another account, or one that has used its hourly allowance, sends nothing but
 * answers exactly as a real send does, and any code then fails as a wrong one does. The refusals the person can be
 * told are about their own account only: it is already theirs, it was revoked from them (R1.12, R1.20), they hold the
 * most of that kind, or they have asked for too many codes.
 *
 * Adding sends the person's other contacts a security notice (CONTACT_ADDED), so someone using a stolen session
 * cannot add a contact of their own quietly. The current password is asked before a code is sent, for the same reason.
 *
 * @phpstan-type Pending array{value: string, kind: string, display: string, code_hash: string, expires_at: string, attempts: int}
 */
class AddOwnContactAction
{
    public const TTL_MINUTES = 5;

    public const MAX_FAILED_ATTEMPTS = 5;

    public const MAX_CODES_PER_CONTACT_PER_HOUR = 5;

    public const MAX_CODES_PER_USER_PER_HOUR = 5;

    /** Per kind, so one contact can be swapped for another: add the new one, then remove the old. */
    public const MAX_PER_KIND = 2;

    /** The limiter prefix of the current-password check, shared with nothing else. */
    public const PASSWORD_LIMITER = 'add-own-contact-password';

    private const WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly OtpSender $sender,
        private readonly AuditService $audits,
        private readonly ContactConflictResolver $resolver,
        private readonly NotificationService $notifications,
        private readonly CurrentPasswordCheck $passwords,
    ) {}

    /**
     * The code in hand for this person, if one is still live: what the screen may show, never the hash.
     *
     * @return array{display: string, expires_at: string}|null
     */
    public function pendingFor(User $user): ?array
    {
        $pending = $this->pending($user);

        if ($pending === null || Carbon::parse($pending['expires_at'])->isPast()) {
            return null;
        }

        return ['display' => $pending['display'], 'expires_at' => $pending['expires_at']];
    }

    /**
     * Send a code to the contact, and keep it for the person to enter. A contact that cannot be added is answered
     * like one that can.
     *
     * @return array{display: string, expires_at: string}
     *
     * @throws ValidationException
     * @throws AuthorizationException
     * @throws CodeNotSent
     */
    public function sendCode(User $user, string $input, mixed $password): array
    {
        $this->authorize($user);

        if (($failure = $this->passwords->failure($user, $password, self::PASSWORD_LIMITER)) !== null) {
            throw ValidationException::withMessages(['password' => $failure]);
        }

        $parsed = ContactNormalizer::parse($input)
            ?? throw ValidationException::withMessages(['contact' => 'Enter a valid email address or Philippine mobile number.']);

        $existing = Contact::byValue($parsed['value'])->first();
        $ownUnverified = $existing !== null && (int) $existing->claiming_user_id === $user->id && $existing->verified_at === null;

        if ($existing !== null && (int) $existing->claiming_user_id === $user->id && $existing->verified_at !== null) {
            throw ValidationException::withMessages(['contact' => 'That is already one of your contacts.']);
        }

        if (! $ownUnverified) {
            $this->assertMayHold($user, $parsed['value'], $parsed['kind']);
        }

        $held = $this->pending($user);

        if ($held !== null && $held['value'] === $parsed['value'] && Carbon::parse($held['expires_at'])->isFuture()) {
            throw ValidationException::withMessages(['contact' => 'A code was already sent. Request a new one once it expires.']);
        }

        $userKey = 'own-contact:issue:user:'.$user->id;

        if (RateLimiter::tooManyAttempts($userKey, self::MAX_CODES_PER_USER_PER_HOUR)) {
            throw ValidationException::withMessages([
                'contact' => 'Too many codes have been requested. Try again in '.RateLimiter::availableIn($userKey).' seconds.',
            ]);
        }

        $contactKey = 'own-contact:issue:'.sha1($parsed['value']);
        $deliver = ($existing === null || $existing->verified_at === null || $ownUnverified)
            && ! RateLimiter::tooManyAttempts($contactKey, self::MAX_CODES_PER_CONTACT_PER_HOUR);

        $code = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        if ($deliver) {
            // The sender takes a Contact; this one is only the address to deliver to and is never saved.
            try {
                $this->sender->send(new Contact(['contact' => $parsed['value'], 'kind' => $parsed['kind']]), $code, $expiresAt);
            } catch (Throwable $exception) {
                // Nothing is kept and no slot is spent, so the person can simply try again.
                throw CodeNotSent::because($exception, 'contact');
            }

            RateLimiter::hit($contactKey, self::WINDOW_SECONDS);
        } else {
            // Nothing is sent, and the hash is of a code nobody holds: the answer and the later failure look the same.
            $code = (string) random_int(100000, 999999).'-unsent';
        }

        RateLimiter::hit($userKey, self::WINDOW_SECONDS);

        $pending = [
            'value' => $parsed['value'],
            'kind' => $parsed['kind']->value,
            'display' => $parsed['display'],
            'code_hash' => Hash::make($code),
            'expires_at' => $expiresAt->toIso8601String(),
            'attempts' => 0,
        ];
        $this->keep($user, $pending);

        return ['display' => $pending['display'], 'expires_at' => $pending['expires_at']];
    }

    /**
     * Check the code and claim the contact as verified. A wrong code is counted, and spent with the fifth.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function confirm(User $user, string $code): Contact
    {
        $this->authorize($user);

        $pending = $this->pending($user);

        if ($pending === null) {
            throw ValidationException::withMessages(['code' => 'Send a code to the contact first.']);
        }

        if (Carbon::parse($pending['expires_at'])->isPast()) {
            $this->forget($user);

            throw ValidationException::withMessages(['code' => 'The code has expired. Request a new one.']);
        }

        if (! Hash::check(trim($code), $pending['code_hash'])) {
            $pending['attempts']++;

            if ($pending['attempts'] >= self::MAX_FAILED_ATTEMPTS) {
                $this->forget($user);

                throw ValidationException::withMessages(['code' => 'Too many incorrect attempts. Request a new code.']);
            }

            $this->keep($user, $pending);

            throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
        }

        $kind = ContactKind::from($pending['kind']);

        $result = DB::transaction(function () use ($user, $pending, $kind): array {
            $existing = Contact::byValue($pending['value'])->lockForUpdate()->first();
            $own = $existing !== null && (int) $existing->claiming_user_id === $user->id;

            if ($own && $existing->verified_at !== null) {
                throw ValidationException::withMessages(['contact' => 'That is already one of your contacts.']);
            }

            if (! $own) {
                $this->assertMayHold($user, $pending['value'], $kind);
            }

            // It became someone else's verified contact since the code was sent.
            if ($existing !== null && ! $own && $existing->verified_at !== null) {
                throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
            }

            if ($existing !== null && ! $own && $existing->claiming_user_id !== null) {
                // The code proves this person controls it, which settles a claim by another account as in R1.4.
                $this->resolver->overrideProven($existing, $user);
                $existing = $existing->fresh();
            }

            $contact = $existing ?? new Contact(['contact' => $pending['value'], 'kind' => $kind->value, 'created_at' => now()]);

            $contact->forceFill([
                'claiming_user_id' => $user->id,
                'user_claimed_at' => $own ? ($existing->user_claimed_at ?? now()) : now(),
                'verified_at' => now(),
                'claim_otp' => null,
                'claim_otp_expiry' => null,
                'otp_resend_count' => 0,
                'failed_attempts' => 0,
            ])->save();

            if (! $own) {
                $this->audits->record(
                    code: 'CONTACT_CLAIMED',
                    subjectType: 'users',
                    subjectId: $user->id,
                    description: "Added {$kind->value} contact {$pending['value']} to their own account",
                    details: ['contact_id' => $contact->id, 'kind' => $kind->value, 'self_service' => true],
                    actor: $user,
                );
            }

            $this->audits->record(
                code: 'CONTACT_VERIFIED',
                subjectType: 'users',
                subjectId: $user->id,
                description: "Verified {$kind->value} contact {$pending['value']} with a code",
                details: ['contact_id' => $contact->id, 'kind' => $kind->value, 'self_service' => true],
                actor: $user,
            );

            return ['contact' => $contact, 'added' => ! $own];
        });

        $this->forget($user);

        if ($result['added']) {
            $this->notifications->create(
                code: 'CONTACT_ADDED',
                payload: ['contact_id' => $result['contact']->id, 'kind' => $kind->value],
                recipients: [new NotificationRecipient($user, AccountRole::All)],
            );
        }

        return $result['contact'];
    }

    /**
     * Only a profile that is not blocked (R2.2); the panel and the API gate the rest of the account.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $user): void
    {
        if ($user->profile?->block_status === ProfileBlockStatus::Blocked) {
            throw new AuthorizationException('A blocked profile\'s contacts cannot be changed.');
        }
    }

    /**
     * What the person may be told about their own account: a contact revoked from them, and the most they may hold.
     *
     * @throws ValidationException
     */
    private function assertMayHold(User $user, string $value, ContactKind $kind): void
    {
        if (RevokedContacts::wasRevokedFrom($value, $user)) {
            throw ValidationException::withMessages(['contact' => 'This contact was revoked from your account. Only an app admin can add it back.']);
        }

        $held = $user->contacts()->where('kind', $kind->value)->count();

        if ($held >= self::MAX_PER_KIND) {
            $noun = $kind === ContactKind::Email ? 'email addresses' : 'mobile numbers';

            throw ValidationException::withMessages(['contact' => "You already have two {$noun}. Remove one before adding another."]);
        }
    }

    /** @return Pending|null */
    private function pending(User $user): ?array
    {
        return Cache::get($this->key($user));
    }

    /** @param  Pending  $pending */
    private function keep(User $user, array $pending): void
    {
        Cache::put($this->key($user), $pending, Carbon::parse($pending['expires_at'])->addMinute());
    }

    private function forget(User $user): void
    {
        Cache::forget($this->key($user));
    }

    private function key(User $user): string
    {
        return 'own-contact:pending:'.$user->id;
    }
}
