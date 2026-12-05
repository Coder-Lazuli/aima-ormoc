<?php

namespace App\Http\Controllers\Api;

use App\Actions\ChangePasswordAction;
use App\Actions\CompleteAccountLinkAction;
use App\Enums\ContactKind;
use App\Exceptions\InvalidAccountLink;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ChangePasswordRequest;
use App\Http\Requests\Api\PasswordResetCodeRequest;
use App\Http\Requests\Api\PasswordResetCompleteRequest;
use App\Http\Requests\Api\PasswordResetRequest;
use App\Http\Resources\Api\AuthSessionResource;
use App\Http\Resources\Api\MessageResource;
use App\Http\Resources\Api\PasswordResetProofResource;
use App\Http\Resources\Api\PasswordResetRequestedResource;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkRequestService;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AccountLinks\PasswordResetProof;
use App\Support\ContactNormalizer;
use Illuminate\Http\JsonResponse;

class PasswordController extends Controller
{
    /**
     * Choose a new password (R1.8). Asks for the current one. The donor's other signed-in devices are signed out; this
     * one stays.
     */
    public function change(ChangePasswordRequest $request, ChangePasswordAction $change): MessageResource
    {
        /** @var User $user */
        $user = $request->user();

        $change->handle($user, $request->string('password')->toString(), $user->currentAccessToken()?->getKey());

        return new MessageResource('Your password was changed. Your other devices were signed out.');
    }

    /**
     * Ask for a new password (R1.9). A mobile number is texted a 6-digit code, since carriers may filter a link in a text,
     * and an email address is emailed one too, to type in the app, which has no page to open a link in. The web sends an
     * email address a link instead. The answer is the same whether or not an account matched.
     *
     * @unauthenticated
     */
    public function requestReset(PasswordResetRequest $request, AccountLinkRequestService $links): JsonResponse
    {
        $contact = $request->string('contact')->toString();

        $links->request($contact, (string) $request->ip(), byCode: true);

        $where = (ContactNormalizer::parse($contact)['kind'] ?? null) === ContactKind::PhoneNumber ? 'texted to that number' : 'emailed to that address';

        return (new PasswordResetRequestedResource(
            "If an account matches, a 6-digit code was {$where}. Enter it here within ".config('account-links.code_minutes').' minutes.',
            'code',
        ))->response()->setStatusCode(202);
    }

    /**
     * Step two for a mobile number (R1.9): the code that was texted. A right code answers with a short-lived `proof` to
     * set the password with; the code is used up only then. Every miss (wrong, expired, used, replaced, dead after too
     * many guesses, a number with no account, a person who is not a donor) gets the same answer, so this cannot be used
     * to find out who has an account.
     *
     * @unauthenticated
     */
    public function confirmCode(PasswordResetCodeRequest $request, AccountLinkService $links, PasswordResetProof $proofs): PasswordResetProofResource|JsonResponse
    {
        $token = $links->redeemCode(ContactNormalizer::canonical($request->string('contact')->toString()), $request->string('code')->toString());

        if ($token === null || ! $token->user->donorAccount?->canSignIn()) {
            return $this->codeNotRight();
        }

        return new PasswordResetProofResource($proofs->issue($token));
    }

    /**
     * Step three for a mobile number (R1.9): the new password. It finishes the code the way the web does (R1.17): the
     * password is stored, the number verified, the code used up and the donor's other devices signed out, and this
     * device is trusted (R1.13). The donor is signed in on it, as the web signs them in, since a donor with only a mobile
     * number has no email to sign in with.
     *
     * @unauthenticated
     */
    public function completeReset(PasswordResetCompleteRequest $request, PasswordResetProof $proofs, CompleteAccountLinkAction $complete): AuthSessionResource|JsonResponse
    {
        $token = $proofs->resolve($request->string('proof')->toString());

        if ($token === null || ! $token->user->donorAccount?->canSignIn()) {
            return $this->codeNotRight();
        }

        try {
            $user = $complete->handleCode($token, $request->string('password')->toString(), $request->string('device_id')->toString());
        } catch (InvalidAccountLink) {
            return $this->codeNotRight();
        }

        return AuthSessionResource::issueFor($user, $request->string('device_id')->toString());
    }

    private function codeNotRight(): JsonResponse
    {
        $message = 'That code is not right, or it has expired. Ask for a new one.';

        return response()->json(['message' => $message, 'errors' => ['code' => [$message]]], 422);
    }
}
