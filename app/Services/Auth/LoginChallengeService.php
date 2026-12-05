<?php

namespace App\Services\Auth;

use App\Exceptions\CodeNotSent;
use App\Models\Contact;
use App\Models\LoginOtpChallenge;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Device\DeviceTrustService;
use App\Services\Otp\OtpSender;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R1.6 / R1.7 — the login-OTP challenge, from deciding whether one is due
 * through to resolving it. One class, because the four steps share a state
 * machine and one caller (the Filament login page):
 *
 * 1. resolveDeviceId() — read or mint the device identifier.
 * 2. resolveChallenge() — decide whether an OTP is needed, and issue it.
 * 3. issue() — put a fresh code on the (user, contact, device) triple.
 * 4. verifyChallenge() — check a submitted code and complete the challenge.
 *
 * Challenge rows are anchored on the (user_id, contact_id, device_id) triple
 * (R1.6-h) and resolution is a find-or-create against the partial-unique
 * "one unresolved row per triple" constraint.
 *
 * Semantics mirror ContactOtpService (hashed code, 5-min TTL, cooldown while
 * live, MAX_FAILED_ATTEMPTS lockout) but are row-anchored rather than
 * contact-anchored.
 */
class LoginChallengeService
{
    public const DEFAULT_TTL_MINUTES = 5;

    public const MAX_FAILED_ATTEMPTS = 5;

    public function __construct(
        private readonly DeviceTrustService $devices,
        private readonly OtpSender $sender,
        private readonly AuditService $audits,
    ) {}

    /**
     * Read the current device id from the cookie, or mint a new one and queue
     * it as a one-year cookie for the next request.
     */
    public function resolveDeviceId(?string $currentDeviceId): string
    {
        if (filled($currentDeviceId)) {
            return $currentDeviceId;
        }

        $deviceId = (string) request()->cookie('device_id', '');

        if ($deviceId === '') {
            $deviceId = (string) Str::uuid();

            Cookie::queue(Cookie::make('device_id', $deviceId, 60 * 24 * 365));
        }

        return $deviceId;
    }

    /**
     * R1.7: challenge_required = (device not trusted) OR (login contact
     * unverified). A pure formula, evaluated before any lookup against
     * login_otp_challenges, so that table only ever comes into play once a
     * challenge has already been determined necessary — it never decides
     * whether one is needed.
     */
    public function challengeRequired(User $user, ?string $deviceId, Contact $loginContact): bool
    {
        if (! $this->devices->isTrusted($user, $deviceId)) {
            return true;
        }

        return $loginContact->verified_at === null;
    }

    /**
     * Decide whether the login requires a challenge and, when one is due,
     * issue an OTP to the login contact.
     *
     * Returns true when a challenge is pending (caller should swap to the OTP
     * form), false when the login can proceed directly. A code that is still
     * live is not sent again: someone who goes back to the credentials form
     * and signs in again carries on to the code already sent, instead of
     * meeting the resend cooldown on a form that has no field to show it.
     */
    public function resolveChallenge(User $user, Contact $contact, string $deviceId): bool
    {
        if (! $this->challengeRequired($user, $deviceId, $contact)) {
            return false;
        }

        if (! $this->hasLiveChallenge($user, $contact, $deviceId)) {
            $this->issue($user, $contact, $deviceId);
        }

        return true;
    }

    private function hasLiveChallenge(User $user, Contact $contact, string $deviceId): bool
    {
        return $this->activeChallenge($user, $contact, $deviceId)?->otp_expiry?->isFuture() === true;
    }

    /**
     * Verify a submitted OTP code against the active challenge for the triple.
     *
     * On success the challenge is resolved, the contact is verified (if it
     * was unverified), and the device is trusted — all in one transaction
     * (R1.6-d).
     *
     * @throws ValidationException on invalid/expired codes or cooldown.
     */
    public function verifyChallenge(User $user, Contact $contact, string $deviceId, string $code): void
    {
        try {
            $verified = $this->verify($user, $contact, $deviceId, $code);
        } catch (ValidationException $exception) {
            // Remap the generic 'otp' key to the nested Livewire form path so
            // the error appears under the OTP challenge form component.
            throw ValidationException::withMessages([
                'data.otpChallenge.otp' => head($exception->errors()['otp'] ?? ['The one-time code is invalid.']),
            ]);
        }

        if (! $verified) {
            throw ValidationException::withMessages([
                'data.otpChallenge.otp' => 'The one-time code is incorrect.',
            ]);
        }
    }

    /**
     * Issue a fresh code for the triple and deliver the plaintext to the login
     * contact. An existing unresolved row is updated (resend/retry); a missing
     * one is created. Re-issuing while the previous code is still live is
     * blocked (cooldown).
     *
     * The code is stored and sent in one transaction: when delivery fails it is taken back with the
     * rest, so the person is not left waiting out a cooldown for a code that never left.
     *
     * @throws ValidationException
     */
    public function issue(User $user, Contact $contact, string $deviceId, int $ttlMinutes = self::DEFAULT_TTL_MINUTES): string
    {
        return DB::transaction(function () use ($user, $contact, $deviceId, $ttlMinutes): string {
            [$code, $expiresAt] = $this->store($user, $contact, $deviceId, $ttlMinutes);

            try {
                $this->sender->send($contact, $code, $expiresAt);
            } catch (Throwable $exception) {
                throw CodeNotSent::because($exception);
            }

            return $code;
        });
    }

    /**
     * @return array{0: string, 1: Carbon} The plaintext code and when it expires.
     */
    private function store(User $user, Contact $contact, string $deviceId, int $ttlMinutes): array
    {
        $challenge = $this->activeChallenge($user, $contact, $deviceId);

        $code = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes($ttlMinutes);

        if ($challenge !== null) {
            if ($challenge->otp_expiry !== null && $challenge->otp_expiry->isFuture()) {
                throw ValidationException::withMessages([
                    'otp' => 'A code was already sent. Request a new one once it expires.',
                ]);
            }

            $challenge->forceFill([
                'otp' => Hash::make($code),
                'otp_expiry' => $expiresAt,
                'resend_count' => ($challenge->resend_count ?? 0) + 1,
                'failed_attempts' => 0,
            ])->save();
        } else {
            try {
                LoginOtpChallenge::create([
                    'user_id' => $user->id,
                    'contact_id' => $contact->id,
                    'device_id' => $deviceId,
                    'otp' => Hash::make($code),
                    'otp_expiry' => $expiresAt,
                    'resend_count' => 0,
                    'failed_attempts' => 0,
                ]);
            } catch (QueryException $exception) {
                // A concurrent issue() for the same active triple won the race;
                // fall back to updating its row (R1.6-h find-or-create).
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                $challenge = $this->activeChallenge($user, $contact, $deviceId);

                if ($challenge === null) {
                    throw $exception;
                }

                $challenge->forceFill([
                    'otp' => Hash::make($code),
                    'otp_expiry' => $expiresAt,
                    'resend_count' => ($challenge->resend_count ?? 0) + 1,
                    'failed_attempts' => 0,
                ])->save();
            }
        }

        return [$code, $expiresAt];
    }

    /**
     * Verify a submitted code against the stored hash. Expired or locked-out
     * codes throw; a plain mismatch returns false after counting the attempt.
     *
     * On success the challenge is resolved and, in a single transaction, any
     * still-unverified login contact is verified and the device is trusted
     * (R1.6-d). Resolved rows are retained, not deleted (R1.6-h).
     */
    public function verify(User $user, Contact $contact, string $deviceId, string $code): bool
    {
        $challenge = $this->activeChallenge($user, $contact, $deviceId);

        if ($challenge === null) {
            throw ValidationException::withMessages([
                'otp' => 'No pending login challenge for this device. Sign in again to request a code.',
            ]);
        }

        if ($challenge->otp === null || $challenge->otp_expiry === null || $challenge->otp_expiry->isPast()) {
            throw ValidationException::withMessages([
                'otp' => 'The code has expired. Request a new one.',
            ]);
        }

        if (! Hash::check($code, $challenge->otp)) {
            $attempts = ($challenge->failed_attempts ?? 0) + 1;

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                // `otp`/`otp_expiry` are NOT NULL, so a lockout cannot clear
                // them in place. Resolving the row retires it the same way a
                // success does: the partial unique index keys on
                // `resolved_at IS NULL`, so a resolved row no longer blocks a
                // future challenge for the same triple.
                $challenge->forceFill([
                    'resolved_at' => now(),
                    'failed_attempts' => 0,
                ])->save();

                throw ValidationException::withMessages([
                    'otp' => 'Too many incorrect attempts. Request a new code.',
                ]);
            }

            $challenge->forceFill(['failed_attempts' => $attempts])->save();

            return false;
        }

        DB::transaction(function () use ($user, $contact, $deviceId, $challenge): void {
            $challenge->forceFill([
                'failed_attempts' => 0,
                'resolved_at' => now(),
            ])->save();

            if ($contact->verified_at === null) {
                $contact->forceFill(['verified_at' => now()])->save();

                // R1.3: the contact is verified by the one-time code, which is
                // what this resolution proved. A challenge that only had to
                // trust a device on an already-verified contact reaches this
                // method but skips the branch, so no audit is written for it.
                $this->audits->record(
                    code: 'CONTACT_VERIFIED',
                    subjectType: 'users',
                    subjectId: $user->id,
                    description: "Verified {$contact->kind->value} contact {$contact->contact} for {$user->name}",
                    details: ['contact_id' => $contact->id, 'kind' => $contact->kind->value],
                    actor: $user,
                );
            }

            $this->devices->trust($user, $deviceId);
        });

        return true;
    }

    private function activeChallenge(User $user, Contact $contact, string $deviceId): ?LoginOtpChallenge
    {
        return LoginOtpChallenge::query()
            ->where('user_id', $user->id)
            ->where('contact_id', $contact->id)
            ->where('device_id', $deviceId)
            ->whereNull('resolved_at')
            ->latest('created_at')
            ->first();
    }

    /**
     * Whether this failure is the "one unresolved challenge per triple" unique
     * index losing a race, as opposed to any other integrity failure.
     *
     * SQLite reports *every* integrity violation as SQLSTATE 23000, foreign
     * keys included, so the code alone cannot distinguish them and would
     * swallow unrelated failures into the find-or-create fallback. Match the
     * driver's own duplicate-key signal instead.
     */
    private function isUniqueViolation(QueryException $exception): bool
    {
        if (DB::getDriverName() === 'mysql') {
            return (int) ($exception->errorInfo[1] ?? 0) === 1062;
        }

        if (DB::getDriverName() === 'sqlite') {
            return str_contains($exception->getMessage(), 'UNIQUE constraint failed')
                && str_contains($exception->getMessage(), 'login_otp_challenges');
        }

        return (string) $exception->getCode() === '23505';
    }
}
