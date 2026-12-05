<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Exceptions\InvalidAccountLink;
use App\Models\AccountToken;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AuditService;
use App\Services\Device\DeviceTrustService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;

/**
 * R1.17 / R1.21: finishing a password reset link, or the code a mobile number gets in its place (R1.9). The person
 * has opened the link or typed the code, chosen a password, and this consumes the token, stores the password, proves
 * the contact it was sent to (which is what makes the person verified, through the contact), and trusts the browser
 * they are on. It is the same for a first password and a reset; only whether the person already had a password
 * (`activation_pending`) differs in what is recorded.
 */
class CompleteAccountLinkAction
{
    public function __construct(
        private readonly AccountLinkService $links,
        private readonly DeviceTrustService $devices,
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @throws InvalidAccountLink when the link is no longer valid
     */
    public function handle(string $plainToken, string $password, string $deviceId): User
    {
        return DB::transaction(function () use ($plainToken, $password, $deviceId): User {
            // Locked, so two simultaneous submits cannot both consume the link.
            $token = AccountToken::query()
                ->where('token_hash', AccountToken::hash($plainToken))
                ->lockForUpdate()
                ->first();

            return $this->complete($token, $password, $deviceId, byCode: false);
        });
    }

    /**
     * Finishes a code. `$redeemed` is the token AccountLinkService::redeemCode answered for the number and code typed,
     * which has already counted the wrong guesses; it is read again here, locked, so two simultaneous submits cannot
     * both consume it.
     *
     * @throws InvalidAccountLink when the code is no longer valid
     */
    public function handleCode(AccountToken $redeemed, string $password, string $deviceId): User
    {
        return DB::transaction(function () use ($redeemed, $password, $deviceId): User {
            $token = AccountToken::query()->whereKey($redeemed->getKey())->lockForUpdate()->first();

            return $this->complete($token, $password, $deviceId, byCode: true);
        });
    }

    private function complete(?AccountToken $token, string $password, string $deviceId, bool $byCode): User
    {
        // A link is completed only by opening it and a code only by typing it, never one by the other.
        if ($token === null || $token->isCode() !== $byCode || ! $this->links->isUsable($token)) {
            throw InvalidAccountLink::noLongerValid();
        }

        $user = $token->user;
        $contact = $token->contact;
        $firstPassword = (bool) $user->activation_pending;

        // Whoever chose it, the owner did: no forced change is left.
        $user->forceFill([
            'password' => $password,
            'activation_pending' => false,
            'require_pw_change' => false,
        ])->save();

        // A reset is how a person takes an account back (a lost phone, a shared password): the app is signed out on
        // every device, and signs in again with the new password (R1.9).
        $user->endAppSessions();

        // The link or code arrived at the contact, so using it proves control of it; the person becomes verified
        // because of that, through the contact (R1.21).
        $contact->forceFill(['verified_at' => $contact->verified_at ?? now(), 'claim_otp' => null, 'claim_otp_expiry' => null, 'failed_attempts' => 0])->save();

        $token->forceFill(['used_at' => now()])->save();

        $this->devices->trust($user, $deviceId);

        $this->audits->record(
            code: 'PASSWORD_RESET_COMPLETED',
            subjectType: 'users',
            subjectId: $user->id,
            description: $firstPassword ? 'First password chosen' : 'Password reset completed',
            details: ['contact_id' => $contact->id, 'first_password' => $firstPassword] + ($byCode ? ['method' => 'code'] : []),
            actor: $user,
        );

        if (! $firstPassword) {
            $this->notifications->create(
                code: 'PASSWORD_RESET_COMPLETED',
                payload: ['contact_id' => $contact->id],
                recipients: [new NotificationRecipient($user, AccountRole::All)],
            );
        }

        return $user->fresh();
    }
}
