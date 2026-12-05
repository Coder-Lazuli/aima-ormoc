<?php

namespace App\Http\Controllers;

use App\Actions\CompleteAccountLinkAction;
use App\Enums\ContactKind;
use App\Exceptions\InvalidAccountLink;
use App\Models\AccountToken;
use App\Models\Contact;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkRequestService;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\Auth\LoginChallengeService;
use App\Services\Auth\RoleAccountResolver;
use App\Services\Auth\RoleSessionManager;
use App\Support\ContactNormalizer;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

/**
 * R1.17 / R1.9: the public pages behind account links. Opening a link only
 * shows the form; the token is consumed by the submit, so mail scanners and
 * link previews that fetch the URL cannot use it up.
 */
class AccountLinkController extends Controller
{
    /** The panels a request may have come from (R1.9). */
    private const PANELS = ['admin', 'facility', 'donor'];

    /** What the three steps of a mobile number's code carry from one page to the next, in the session (R1.9). */
    private const CODE_CONTACT = 'account_code.contact';

    private const CODE_TOKEN = 'account_code.token';

    public function show(string $token, AccountLinkService $links): View|Response
    {
        $found = $links->find($token);

        if ($found === null) {
            return response()->view('account-link.invalid', [], 410);
        }

        return view('account-link.set-password', [
            'firstPassword' => (bool) $found->user->activation_pending,
            'name' => $found->user->name,
            'contact' => $found->contact->contact,
            'action' => route('account-link.reset.submit', ['token' => $token]),
        ]);
    }

    public function submit(Request $request, string $token, CompleteAccountLinkAction $action, LoginChallengeService $devices, RoleAccountResolver $roles): RedirectResponse|View|Response
    {
        $validated = $request->validate([
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $first = $this->isFirstPassword($token);

        try {
            $user = $action->handle($token, $validated['password'], $devices->resolveDeviceId(null));
        } catch (InvalidAccountLink) {
            // Only a link that cannot be used. Any other failure while finishing is a real error and is left to
            // be reported, not shown as an expired link.
            return response()->view('account-link.invalid', [], 410);
        }

        return $this->signIn($request, $user, $first, $roles);
    }

    private function isFirstPassword(string $token): bool
    {
        return (bool) AccountToken::query()->where('token_hash', AccountToken::hash($token))->first()?->user?->activation_pending;
    }

    public function showRequest(Request $request): View
    {
        return view('account-link.request', ['sent' => false, ...$this->signInLink($request)]);
    }

    /**
     * The way back to the sign-in the person came from. Only a known panel id is accepted and the
     * URL is built here, so the query string can never point anywhere else.
     *
     * @return array{panel: ?string, signInUrl: ?string}
     */
    private function signInLink(Request $request): array
    {
        $panel = $request->input('panel');

        if (! is_string($panel) || ! in_array($panel, self::PANELS, true)) {
            return ['panel' => null, 'signInUrl' => null];
        }

        return ['panel' => $panel, 'signInUrl' => Filament::getPanel($panel)->getLoginUrl()];
    }

    /**
     * R1.9: ask for a link or a code by contact. An email gets the link, and every outcome returns the same page and
     * message, so the form cannot be used to find out whether an address belongs to an account. A valid mobile number
     * is sent a code when it belongs to an account that may have one, and the person goes on to the page that asks for
     * it; every valid number goes there alike, so the step tells nothing either. Nothing is sent unless the contact is
     * claimed by an account that can use it.
     */
    public function submitRequest(Request $request, AccountLinkRequestService $requests): View|RedirectResponse
    {
        $validated = $request->validate(['contact' => ['required', 'string', 'max:255']]);

        // The limits, the lookup and the same-answer rule are the service's, shared with the donor API.
        $requests->request($validated['contact'], (string) $request->ip());

        $parsed = ContactNormalizer::parse($validated['contact']);

        if (($parsed['kind'] ?? null) === ContactKind::PhoneNumber) {
            $request->session()->put(self::CODE_CONTACT, $parsed['value']);
            $request->session()->forget(self::CODE_TOKEN);

            return redirect()->route('account-link.code', $this->panelParameters($request));
        }

        return view('account-link.request', ['sent' => true, ...$this->signInLink($request)]);
    }

    /** The panel the person came from, carried to the next page, or nothing for an unknown one. */
    private function panelParameters(Request $request): array
    {
        return array_filter(['panel' => $this->signInLink($request)['panel']]);
    }

    /**
     * R1.9, step two for a mobile number: the page that asks for the code, reached from the request page with the
     * number it was sent to. Without one there is nothing to ask, so the person starts again.
     */
    public function showCode(Request $request): View|RedirectResponse
    {
        $contact = $request->session()->get(self::CODE_CONTACT);

        if (! is_string($contact)) {
            return redirect()->route('account-link.request', $this->panelParameters($request));
        }

        return view('account-link.code', [
            'number' => ContactNormalizer::parse($contact)['display'] ?? $contact,
            'contact' => $contact,
            ...$this->signInLink($request),
        ]);
    }

    /**
     * R1.9: the code typed for the number the person gave. Every miss (wrong, expired, used, replaced, dead after too
     * many guesses, or a number with no account) gets the same answer, so the page cannot be used to find out who has
     * an account; a wrong guess is counted against the code. A right one moves on to choosing the password, and the
     * code is used up only there.
     */
    public function submitCode(Request $request, AccountLinkService $links): RedirectResponse
    {
        $contact = $request->session()->get(self::CODE_CONTACT);

        if (! is_string($contact)) {
            return redirect()->route('account-link.request', $this->panelParameters($request));
        }

        // A code is read with the spaces a person may type in it ("482 913").
        $request->merge(['code' => preg_replace('/\D/', '', (string) $request->input('code'))]);
        $validated = $request->validate(['code' => ['required', 'digits:6']]);

        $token = $links->redeemCode($contact, $validated['code']);

        if ($token === null) {
            return redirect()
                ->route('account-link.code', $this->panelParameters($request))
                ->withErrors(['code' => 'That code is not right, or it has expired. Ask for a new one.']);
        }

        $request->session()->put(self::CODE_TOKEN, $token->getKey());

        return redirect()->route('account-link.code.password', $this->panelParameters($request));
    }

    /**
     * The code a person has already typed correctly in this session, while it can still be used; otherwise null.
     */
    private function verifiedCode(Request $request, AccountLinkService $links): ?AccountToken
    {
        $id = $request->session()->get(self::CODE_TOKEN);
        $token = is_int($id) ? AccountToken::query()->with(['user.profile', 'contact'])->find($id) : null;

        return $token !== null && $token->isCode() && ! $token->isUsed() && $links->isUsable($token) ? $token : null;
    }

    /** A code that has gone cold (used up, expired, or replaced by a newer one): back to the start. */
    private function codeGoneCold(Request $request): RedirectResponse
    {
        $request->session()->forget([self::CODE_CONTACT, self::CODE_TOKEN]);

        return redirect()
            ->route('account-link.request', $this->panelParameters($request))
            ->withErrors(['contact' => 'That code has expired. Enter your number again to get a new one.']);
    }

    /**
     * R1.9, step three for a mobile number: choosing the password, for a person whose code was right.
     */
    public function showNewPassword(Request $request, AccountLinkService $links): View|RedirectResponse
    {
        $token = $this->verifiedCode($request, $links);

        if ($token === null) {
            return $this->codeGoneCold($request);
        }

        return view('account-link.set-password', [
            'firstPassword' => (bool) $token->user->activation_pending,
            'name' => $token->user->name,
            'contact' => null,
            'action' => route('account-link.code.password.submit'),
        ]);
    }

    /**
     * R1.9: the new password, which finishes the code the way a link is finished (R1.17): the password is stored, the
     * number verified, the browser trusted, the code used up, and the person signed in.
     */
    public function submitNewPassword(Request $request, AccountLinkService $links, CompleteAccountLinkAction $action, LoginChallengeService $devices, RoleAccountResolver $roles): RedirectResponse
    {
        $token = $this->verifiedCode($request, $links);

        if ($token === null) {
            return $this->codeGoneCold($request);
        }

        $validated = $request->validate([
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $first = (bool) $token->user->activation_pending;

        try {
            $user = $action->handleCode($token, $validated['password'], $devices->resolveDeviceId(null));
        } catch (InvalidAccountLink) {
            return $this->codeGoneCold($request);
        }

        $request->session()->forget([self::CODE_CONTACT, self::CODE_TOKEN]);

        return $this->signIn($request, $user, $first, $roles);
    }

    /**
     * The link was the proof, so the person is signed in on the panel of the
     * first role they may use. The Terms and forced-password gates are
     * middleware and apply on the first request there. When no role can be
     * entered (the account was locked meanwhile), nothing is signed in.
     */
    private function signIn(Request $request, User $user, bool $firstPassword, RoleAccountResolver $roles): RedirectResponse
    {
        $option = $roles->firstSignInOption($user);

        if ($option === null) {
            // A self-deactivated donor is signed in like anyone else; the donor panel then holds
            // them on the reactivation page until they confirm (R2.1).
            if ($roles->hasDeactivatedDonorAccess($user)) {
                Auth::guard('donor')->login($user);
                $request->session()->regenerate();

                Notification::make()->success()->title('Your password was changed')->send();

                return redirect(Filament::getPanel('donor')->getUrl());
            }

            return redirect('/');
        }

        Auth::guard($option->context->guard())->login($user);
        $request->session()->regenerate();
        app(RoleSessionManager::class)->activate($option);

        Notification::make()
            ->success()
            ->title($firstPassword ? 'Your account is ready' : 'Your password was changed')
            ->send();

        return redirect(Filament::getPanel($option->context->panelId())->getUrl($option->tenant));
    }
}
