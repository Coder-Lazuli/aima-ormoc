<?php

namespace App\Services\AccountLinks;

use App\Models\AccountToken;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * R1.9: what the donor app carries from "the code was right" to "here is the new password". The web keeps this in its
 * session; an app has none, so the server hands back a sealed note naming the code's token and a time, and takes it
 * back at the last step. It holds nothing the server does not already have and needs no table.
 *
 * It is worth no more than the code it came from: it dies when that code expires, is used up or is replaced, and it
 * can only be opened by this server. The code is used up only when the password is set (as on the web), so a weak
 * password does not cost the donor their code.
 */
final class PasswordResetProof
{
    public function __construct(private readonly AccountLinkService $links) {}

    public function issue(AccountToken $token): string
    {
        return Crypt::encryptString(json_encode([
            'token' => $token->getKey(),
            'until' => $token->expires_at->getTimestamp(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The code's token while the proof is good, otherwise null (garbage, someone else's note, expired, used, replaced).
     */
    public function resolve(string $proof): ?AccountToken
    {
        try {
            $note = json_decode(Crypt::decryptString($proof), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($note) || ! is_int($note['token'] ?? null) || ! is_int($note['until'] ?? null) || $note['until'] < now()->getTimestamp()) {
            return null;
        }

        $token = AccountToken::query()->with(['user.profile', 'user.donorAccount', 'contact'])->find($note['token']);

        return $token !== null && $token->isCode() && $token->used_at === null && $this->links->isUsable($token) ? $token : null;
    }
}
