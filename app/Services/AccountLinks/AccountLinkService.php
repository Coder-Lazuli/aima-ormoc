<?php

namespace App\Services\AccountLinks;

use App\Enums\AccountRole;
use App\Enums\ContactKind;
use App\Enums\ProfileBlockStatus;
use App\Models\AccountToken;
use App\Models\Contact;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Auth\RoleAccountResolver;
use App\Support\ActorRole;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R1.17 / R1.21: issues, delivers and validates the password reset link, the one
 * single-use link for setting a first password and for resetting one.
 *
 * A link is a random token whose SHA-256 is stored, with the user, the contact it
 * was sent to and an expiry. Issuing a new one removes every earlier unused link
 * for that account. It lasts longer while the person has no password yet (an
 * invitation) than once they have one.
 *
 * A mobile number is sent no link, since carriers may filter one in a text. Only when the person asks on the
 * forgot-password page does it get a 6-digit code instead (R1.9), with the same eligibility rules, a short life and
 * a few wrong guesses; staff, registration and a replaced contact never send one. An email address is sent the same
 * kind of code when the person asks from the app, which has no browser page to open a link in; the web sends it the link.
 */
class AccountLinkService
{
    /** What a code is checked against when none exists, so a stranger cannot tell by the time it takes. */
    private const DUMMY_CODE_HASH = '$2y$12$EVTozs8vxrEggoYCCKHUd.XT0/YxGibtFpuwYJuoS95xXLlDwfQhO';

    public function __construct(
        private readonly AccountLinkSender $sender,
        private readonly AccountCodeSender $codeSender,
        private readonly AuditService $audits,
        private readonly RoleAccountResolver $roles,
    ) {}

    /** 24 hours for someone still to choose a first password, 15 minutes once they have one. */
    public function lifetimeEndsAt(User $user): CarbonInterface
    {
        return $user->activation_pending
            ? now()->addHours(config('account-links.activation_hours'))
            : now()->addMinutes(config('account-links.reset_minutes'));
    }

    /**
     * Where a link may go (R1.21): only to verified contacts when the person has any,
     * so an extra unproven contact can never redirect it; otherwise to any contact they
     * have claimed, because opening the link is what proves it.
     *
     * @return Collection<int, Contact>
     */
    public function eligibleContacts(User $user): Collection
    {
        $claimed = Contact::query()->where('claiming_user_id', $user->getKey())->orderBy('id')->get();
        $verified = $claimed->whereNotNull('verified_at');

        return $verified->isNotEmpty() ? $verified->values() : $claimed;
    }

    /**
     * Where staff or registration may send a link: the eligible contacts that are an email. A mobile number is sent no
     * link; the person asks for a code on Forgot password (R1.9).
     *
     * @return Collection<int, Contact>
     */
    public function linkContacts(User $user): Collection
    {
        return $this->eligibleContacts($user)->filter(fn (Contact $contact): bool => $contact->kind !== ContactKind::PhoneNumber)->values();
    }

    public function isEligible(User $user, Contact $contact): bool
    {
        return $this->eligibleContacts($user)->contains(fn (Contact $eligible): bool => $eligible->is($contact));
    }

    /**
     * Send the password reset link to `$contact`, audited as the person's own request, or
     * as the staff member's when `$actor` sends it on their behalf.
     *
     * `$registration` marks the first link of a person registered just now, which the staff
     * limits (R1.17) do not apply to.
     *
     * @throws ValidationException when the contact may not receive it
     */
    public function send(User $user, Contact $contact, ?User $actor = null, bool $registration = false): void
    {
        if (! $this->isEligible($user, $contact)) {
            throw ValidationException::withMessages(['contact' => 'A link cannot be sent to that contact.']);
        }

        // A mobile number is sent a code, and only when the person asks for it (sendCode).
        if ($contact->kind === ContactKind::PhoneNumber) {
            throw ValidationException::withMessages(['contact' => 'A mobile number is not sent a link. The person asks for a code on Forgot password.']);
        }

        // The first link of a newly registered person goes to a brand-new contact and is not held to
        // the staff limits, which would otherwise cap how many people can be registered an hour.
        $limited = $actor !== null && ! $registration;

        if ($limited) {
            $this->guardStaffLimits($actor, $contact);
        }

        $firstPassword = (bool) $user->activation_pending;
        $expiresAt = $this->issueAndSend($user, $contact, $actor);

        if ($limited) {
            RateLimiter::hit(self::staffContactKey($actor, $contact), self::WINDOW_SECONDS);
            RateLimiter::hit(self::staffKey($actor), self::WINDOW_SECONDS);
        }

        $this->audits->record(
            code: 'PASSWORD_RESET_REQUESTED',
            subjectType: 'users',
            subjectId: $user->id,
            description: ($firstPassword ? 'Sent the password link to ' : 'Password reset requested for ').$user->name,
            details: [
                'contact_id' => $contact->id,
                'kind' => $contact->kind->value,
                'first_password' => $firstPassword,
                'by_staff' => $actor !== null,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            actor: $actor ?? $user,
            // A staff member is recorded in their own role (an app admin, or their facility's kind and role).
            actorRole: $actor === null ? null : ($actor->appAdminAccount?->suspended === false
                ? AccountRole::AppAdministrator->value
                : ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value),
        );
    }

    /** The window the staff limits are counted over. */
    private const WINDOW_SECONDS = 3600;

    /**
     * R1.17: a staff member may send only so many links an hour, to one contact and in all.
     * Checked before anything is sent and counted only once a link went out, so a refused or
     * failed attempt costs nothing.
     *
     * @throws ValidationException
     */
    private function guardStaffLimits(User $actor, Contact $contact): void
    {
        foreach ([
            [self::staffContactKey($actor, $contact), (int) config('account-links.staff_per_contact_per_hour'), 'You have sent too many links to this contact.'],
            [self::staffKey($actor), (int) config('account-links.staff_per_hour'), 'You have sent too many links in the last hour.'],
        ] as [$key, $max, $message]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages(['contact' => $message.' Try again in '.(int) ceil(RateLimiter::availableIn($key) / 60).' minutes.']);
            }
        }
    }

    private static function staffContactKey(User $actor, Contact $contact): string
    {
        return 'account-link:staff:'.$actor->id.':contact:'.$contact->id;
    }

    private static function staffKey(User $actor): string
    {
        return 'account-link:staff:'.$actor->id;
    }

    /**
     * The 6-digit code a mobile number gets in place of a link (R1.9), and an email address when the person asks from the
     * app, only for the person's own forgot-password request: the caller has applied the request limits, and no staff
     * member sends one. It goes only to a contact R1.21 allows, replaces every earlier unused link or code of the
     * account, and is stored only as a hash.
     *
     * @throws ValidationException when the contact is not one the person may be sent a code at
     */
    public function sendCode(User $user, Contact $contact): void
    {
        if (! $this->isEligible($user, $contact)) {
            throw ValidationException::withMessages(['contact' => 'A code cannot be sent to that contact.']);
        }

        $firstPassword = (bool) $user->activation_pending;
        $code = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes((int) config('account-links.code_minutes'));

        $token = DB::transaction(function () use ($user, $contact, $code, $expiresAt): AccountToken {
            AccountToken::query()->where('user_id', $user->id)->whereNull('used_at')->delete();

            return AccountToken::create([
                'user_id' => $user->id,
                'contact_id' => $contact->id,
                'token_hash' => AccountToken::hash(bin2hex(random_bytes(32))),
                'code_hash' => Hash::make($code),
                'failed_attempts' => 0,
                'expires_at' => $expiresAt,
                'created_by' => null,
                'created_at' => now(),
            ]);
        });

        try {
            $this->codeSender->send($user, $contact, $code, $expiresAt);
        } catch (Throwable $exception) {
            $token->delete();

            throw $exception;
        }

        $this->audits->record(
            code: 'PASSWORD_RESET_REQUESTED',
            subjectType: 'users',
            subjectId: $user->id,
            description: ($firstPassword ? 'Asked for a code to set the password: ' : 'Asked for a code to reset the password: ').$user->name,
            details: [
                'contact_id' => $contact->id,
                'kind' => $contact->kind->value,
                'first_password' => $firstPassword,
                'by_staff' => false,
                'method' => 'code',
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            actor: $user,
        );
    }

    /**
     * Checks a code typed with the mobile number it was sent to (R1.9), and answers the token it belongs to, or null
     * for every kind of miss alike, so nothing says whether the number has an account. A wrong guess counts against
     * the code, and it dies at the limit, so a new one has to be asked for. Completing the password is the caller's:
     * it re-checks the token and uses it up.
     */
    public function redeemCode(string $canonicalContact, string $code): ?AccountToken
    {
        $contact = Contact::query()->where('contact', $canonicalContact)->whereNotNull('claiming_user_id')->first();
        $token = $contact === null ? null : AccountToken::query()
            ->where('contact_id', $contact->id)
            ->whereNotNull('code_hash')
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        $max = (int) config('account-links.code_max_attempts');

        // Equal work whether or not a code exists, so the time taken tells a stranger nothing.
        $matches = Hash::check($code, $token?->code_hash ?? self::DUMMY_CODE_HASH);

        if ($token === null || $token->isExpired() || $token->failed_attempts >= $max || ! $this->isUsable($token)) {
            return null;
        }

        if (! $matches) {
            $token->increment('failed_attempts');

            if ($token->refresh()->failed_attempts >= $max) {
                $token->delete();
            }

            return null;
        }

        return $token;
    }

    /**
     * The usable token for a plain token from a link, or null when it is unknown,
     * expired, used, or no longer valid for its account (see isUsable()).
     */
    public function find(string $plainToken): ?AccountToken
    {
        $token = AccountToken::query()
            ->with(['user.profile', 'contact'])
            ->where('token_hash', AccountToken::hash($plainToken))
            ->first();

        return $token !== null && $this->isUsable($token) ? $token : null;
    }

    /**
     * A link is only good while: it is unused and unexpired; the contact it was
     * sent to is still claimed by that user and still one a link may go to (a claim
     * overridden since means the address now belongs to someone else, and a contact
     * verified since means unproven ones no longer qualify); and the profile is not
     * blocked.
     */
    public function isUsable(AccountToken $token): bool
    {
        if ($token->isUsed() || $token->isExpired()) {
            return false;
        }

        $user = $token->user;
        $contact = $token->contact;

        if ($user === null || $contact === null || (int) $contact->claiming_user_id !== (int) $user->id) {
            return false;
        }

        if (! $this->isEligible($user, $contact)) {
            return false;
        }

        // A blocked profile, or an account with no role left that may sign in
        // (suspended, deactivated, facility not active), has nothing to use a
        // link for, whatever the token says.
        return $user->profile?->block_status !== ProfileBlockStatus::Blocked && $this->roles->canSignInOrReactivate($user);
    }

    /**
     * Delete every unused link of a user once they can no longer sign in at all
     * (profile blocked, or their last usable role suspended or deactivated).
     * Called after those changes, so a link sent earlier cannot be used later.
     * A user who still has a usable role keeps their links.
     */
    public function revokeIfLockedOut(User $user): void
    {
        if ($this->roles->canSignInOrReactivate($user)) {
            return;
        }

        AccountToken::query()->where('user_id', $user->id)->whereNull('used_at')->delete();
    }

    private function issueAndSend(User $user, Contact $contact, ?User $createdBy): CarbonInterface
    {
        $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = $this->lifetimeEndsAt($user);

        DB::transaction(function () use ($user, $contact, $createdBy, $plain, $expiresAt): void {
            AccountToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->delete();

            AccountToken::create([
                'user_id' => $user->id,
                'contact_id' => $contact->id,
                'token_hash' => AccountToken::hash($plain),
                'expires_at' => $expiresAt,
                'created_by' => $createdBy?->id,
                'created_at' => now(),
            ]);
        });

        $this->sender->send($user, $contact, route('account-link.reset', ['token' => $plain]), $expiresAt);

        return $expiresAt;
    }
}
