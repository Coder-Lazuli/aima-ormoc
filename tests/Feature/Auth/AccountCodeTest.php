<?php

use App\Actions\CompleteAccountLinkAction;
use App\Exceptions\InvalidAccountLink;
use App\Jobs\DeliverNotificationContact;
use App\Mail\AccountCodeMail;
use App\Models\AccountToken;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\AccountLinks\AccountCodeSender;
use App\Services\AccountLinks\AccountLinkRequestService;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AccountLinks\MailAccountCodeSender;
use App\Services\Sms\SmsSender;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
| R1.9 / R1.17 / R1.21 — a mobile number is sent no link, since carriers may filter one in a text: when the person asks
| on the forgot-password page it gets a 6-digit code instead, with a short life and a few wrong guesses.
*/

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    $this->codes = new class implements AccountCodeSender
    {
        /** @var list<array{contact: string, code: string}> */
        public array $sent = [];

        public bool $fail = false;

        public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
        {
            if ($this->fail) {
                throw new RuntimeException('The SMS gateway is down.');
            }

            $this->sent[] = ['contact' => $contact->contact, 'code' => $code];
        }
    };
    app()->instance(AccountCodeSender::class, $this->codes);

    $this->links = new class implements AccountLinkSender
    {
        /** @var list<string> */
        public array $sent = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->sent[] = $contact->contact;
        }
    };
    app()->instance(AccountLinkSender::class, $this->links);
});

/**
 * A person with a password and a verified mobile number, or still awaiting a first password.
 *
 * @return array{0: User, 1: Contact}
 */
function accountCodePerson(bool $pending = false, string $number = '+639123456789'): array
{
    $user = User::factory()->withAppAdmin()->create([
        'status' => $pending ? 'UNVERIFIED' : 'VERIFIED',
        'verified_at' => $pending ? null : now(),
        'activation_pending' => $pending,
    ]);

    $contact = Contact::create([
        'contact' => $number, 'kind' => 'PHONE_NUMBER', 'claiming_user_id' => $user->id,
        'user_claimed_at' => now(), 'verified_at' => $pending ? null : now(), 'created_at' => now(),
    ]);

    return [$user, $contact];
}

it('sends a code to a mobile number, stores only its hash, and lets it live 15 minutes (R1.9, R1.17)', function (bool $pending): void {
    $this->freezeSecond();
    [$user, $contact] = accountCodePerson($pending);

    app(AccountLinkService::class)->sendCode($user, $contact);

    $sent = $this->codes->sent[0];
    $token = AccountToken::query()->where('contact_id', $contact->id)->sole();

    expect($sent['contact'])->toBe('+639123456789')
        ->and($sent['code'])->toMatch('/^\d{6}$/')
        ->and(Hash::check($sent['code'], $token->code_hash))->toBeTrue()
        ->and($token->code_hash)->not->toContain($sent['code'])
        ->and($token->failed_attempts)->toBe(0)
        ->and($token->expires_at->equalTo(now()->addMinutes(15)))->toBeTrue();
})->with(['has a password' => false, 'awaiting a first password' => true]);

it('records that a code was asked for, and never the code (R1.17)', function (): void {
    [$user, $contact] = accountCodePerson();

    app(AccountLinkService::class)->sendCode($user, $contact);

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_REQUESTED'))->sole();

    expect($audit->details['method'])->toBe('code')
        ->and(json_encode($audit->getAttributes()))->not->toContain($this->codes->sent[0]['code']);
});

it('replaces every earlier unused link or code of the account (R1.17)', function (): void {
    [$user, $contact] = accountCodePerson();
    AccountToken::create([
        'user_id' => $user->id, 'contact_id' => $contact->id, 'token_hash' => AccountToken::hash('an-old-link'),
        'expires_at' => now()->addMinutes(10), 'created_at' => now(),
    ]);

    app(AccountLinkService::class)->sendCode($user, $contact);
    app(AccountLinkService::class)->sendCode($user, $contact);

    expect(AccountToken::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('puts no link in the text a mobile number gets (R1.17)', function (): void {
    [$user, $contact] = accountCodePerson();
    $texts = new class implements SmsSender
    {
        /** @var list<string> */
        public array $sent = [];

        public function send(string $to, string $message): void
        {
            $this->sent[] = $message;
        }
    };

    (new MailAccountCodeSender($texts))->send($user, $contact, '482913', now()->addMinutes(15));

    expect($texts->sent[0])->toContain('482913')->not->toContain('http')->not->toContain('://')
        ->and(strlen($texts->sent[0]))->toBeLessThanOrEqual(160);
});

it('sends a mobile number no link, whoever asks (R1.17, R1.21)', function (): void {
    [$user, $contact] = accountCodePerson();

    expect(fn () => app(AccountLinkService::class)->send($user, $contact))->toThrow(ValidationException::class);

    expect($this->links->sent)->toBeEmpty()->and(AccountToken::query()->count())->toBe(0);
});

it('sends a code only to a contact R1.21 allows, an email included (R1.21)', function (): void {
    [$user] = accountCodePerson();
    // The person has a verified contact, so an extra unproven contact, of either kind, can never redirect a code.
    $unprovenNumber = Contact::create(['contact' => '+639987654321', 'kind' => 'PHONE_NUMBER', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    $unprovenEmail = Contact::create(['contact' => 'unproven@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    foreach ([$unprovenNumber, $unprovenEmail] as $contact) {
        expect(fn () => app(AccountLinkService::class)->sendCode($user, $contact))->toThrow(ValidationException::class);
    }

    expect($this->codes->sent)->toBeEmpty()->and(AccountToken::query()->count())->toBe(0);

    $email = Contact::create(['contact' => 'someone@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    app(AccountLinkService::class)->sendCode($user, $email);

    expect($this->codes->sent[0]['contact'])->toBe('someone@example.com')
        ->and(AccountToken::query()->where('contact_id', $email->id)->whereNotNull('code_hash')->count())->toBe(1);
});

it('emails an email contact the code in the message, never a link, and not in the subject (R1.9, R1.17)', function (): void {
    Mail::fake();
    [$user] = accountCodePerson();
    $email = Contact::create(['contact' => 'someone@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    app(MailAccountCodeSender::class)->send($user, $email, '482913', now()->addMinutes(15));

    Mail::assertSent(AccountCodeMail::class, function (AccountCodeMail $mail): bool {
        $html = $mail->render();

        return $mail->hasTo('someone@example.com')
            && str_contains($html, '482913')
            && ! str_contains($html, '/password/reset')
            && ! str_contains($mail->envelope()->subject, '482913');
    });
});

it('leaves no code behind when it could not be delivered (R1.17)', function (): void {
    [$user, $contact] = accountCodePerson();
    $this->codes->fail = true;

    expect(fn () => app(AccountLinkService::class)->sendCode($user, $contact))->toThrow(RuntimeException::class);

    expect(AccountToken::query()->count())->toBe(0);
});

it('accepts the right code with its number, once it was asked for (R1.9)', function (): void {
    [$user, $contact] = accountCodePerson();
    app(AccountLinkService::class)->sendCode($user, $contact);

    $token = app(AccountLinkService::class)->redeemCode('+639123456789', $this->codes->sent[0]['code']);

    expect($token?->user_id)->toBe($user->id);
});

it('refuses a wrong, expired, used or replaced code, and an unknown number, all alike (R1.9)', function (): void {
    [$user, $contact] = accountCodePerson();
    $service = app(AccountLinkService::class);

    $service->sendCode($user, $contact);
    $first = $this->codes->sent[0]['code'];
    $service->sendCode($user, $contact);
    $second = $this->codes->sent[1]['code'];

    expect($service->redeemCode('+639123456789', $first))->toBeNull()
        ->and($service->redeemCode('+639000000000', $second))->toBeNull()
        ->and($service->redeemCode('+639123456789', $second))->not->toBeNull();

    AccountToken::query()->update(['used_at' => now()]);
    expect($service->redeemCode('+639123456789', $second))->toBeNull();

    $service->sendCode($user, $contact);
    $third = $this->codes->sent[2]['code'];
    $this->travel(16)->minutes();

    expect($service->redeemCode('+639123456789', $third))->toBeNull();
});

it('kills a code after five wrong guesses, so the right one no longer works (R1.9)', function (): void {
    [$user, $contact] = accountCodePerson();
    $service = app(AccountLinkService::class);
    $service->sendCode($user, $contact);
    $right = $this->codes->sent[0]['code'];
    $wrong = $right === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $guess) {
        expect($service->redeemCode('+639123456789', $wrong))->toBeNull();
    }
    expect(AccountToken::query()->sole()->failed_attempts)->toBe(4);

    expect($service->redeemCode('+639123456789', $wrong))->toBeNull()
        ->and(AccountToken::query()->count())->toBe(0)
        ->and($service->redeemCode('+639123456789', $right))->toBeNull();
});

it('sends a code, not a link, when a mobile number asks on the request page, within the same limits (R1.9)', function (): void {
    [$user] = accountCodePerson();

    foreach (range(1, 4) as $try) {
        app(AccountLinkRequestService::class)->request('0912 345 6789', '203.0.113.9');
    }

    expect($this->codes->sent)->toHaveCount(3)
        ->and($this->codes->sent[0]['contact'])->toBe('+639123456789')
        ->and($this->links->sent)->toBeEmpty();
});

it('sends a valid mobile number on to the code page, and keeps an email on the request page (R1.9)', function (): void {
    accountCodePerson();

    $this->post(route('account-link.request.submit'), ['contact' => '0912 345 6789', 'panel' => 'donor'])
        ->assertRedirect(route('account-link.code', ['panel' => 'donor']));

    expect($this->codes->sent)->toHaveCount(1)->and($this->codes->sent[0]['contact'])->toBe('+639123456789');

    $this->post(route('account-link.request.submit'), ['contact' => 'someone@example.com'])
        ->assertOk()
        ->assertSee('we have sent one');

    expect($this->codes->sent)->toHaveCount(1);
});

it('sends every valid mobile number on to the code page alike, so the step says nothing about who has an account (R1.9)', function (): void {
    accountCodePerson();

    $this->post(route('account-link.request.submit'), ['contact' => '+639000000000'])->assertRedirect(route('account-link.code'));

    expect($this->codes->sent)->toBeEmpty();
});

it('asks for the code and then the password only in order, starting from the request page (R1.9)', function (): void {
    $this->get(route('account-link.code'))->assertRedirect(route('account-link.request'));
    $this->post(route('account-link.code.submit'), ['code' => '123456'])->assertRedirect(route('account-link.request'));
    $this->get(route('account-link.code.password'))->assertRedirect(route('account-link.request'));
    $this->post(route('account-link.code.password.submit'), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])->assertRedirect(route('account-link.request'));
});

it('sets the password after the right code, signs in, trusts the browser and uses the code up (R1.9, R1.17)', function (bool $pending): void {
    [$user, $contact] = accountCodePerson($pending);

    $this->post(route('account-link.request.submit'), ['contact' => '0912 345 6789']);
    $code = $this->codes->sent[0]['code'];

    $this->get(route('account-link.code'))->assertOk()->assertSee('+63 912 345 6789');

    // The code as a person reads it from a text, with a space in it.
    $this->post(route('account-link.code.submit'), ['code' => substr($code, 0, 3).' '.substr($code, 3)])
        ->assertRedirect(route('account-link.code.password'));

    $this->get(route('account-link.code.password'))->assertOk()->assertSee($pending ? 'Set your password' : 'Choose a new password');

    $this->post(route('account-link.code.password.submit'), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])
        ->assertRedirect(Filament::getPanel('admin')->getUrl())
        ->assertCookie('device_id');

    $user->refresh();
    $contact->refresh();
    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_COMPLETED'))->where('subject_id', $user->id)->sole();

    expect(Auth::guard('web')->id())->toBe($user->id)
        ->and(Hash::check('my-own-pass-1', $user->password))->toBeTrue()
        ->and($user->activation_pending)->toBeFalse()
        ->and($user->status->value)->toBe('VERIFIED')
        ->and($contact->verified_at)->not->toBeNull()
        ->and(UserTrustedDevice::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(AccountToken::query()->sole()->used_at)->not->toBeNull()
        ->and($audit->details['method'])->toBe('code')
        ->and(json_encode($audit->getAttributes()))->not->toContain($code);
})->with(['has a password' => false, 'awaiting a first password' => true]);

it('works once (R1.9)', function (): void {
    accountCodePerson();
    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $code = $this->codes->sent[0]['code'];

    $this->post(route('account-link.code.submit'), ['code' => $code]);
    $this->post(route('account-link.code.password.submit'), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])
        ->assertRedirect(Filament::getPanel('admin')->getUrl());
    Auth::guard('web')->logout();

    // Typed again, on a number given again: the code is used up.
    $this->withSession(['account_code.contact' => '+639123456789'])
        ->post(route('account-link.code.submit'), ['code' => $code])
        ->assertSessionHasErrors('code');

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('answers a wrong code, an expired code and a number with no account alike, and counts the wrong guesses (R1.9)', function (): void {
    accountCodePerson();
    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $code = $this->codes->sent[0]['code'];
    $wrong = $code === '000000' ? '111111' : '000000';

    $this->post(route('account-link.code.submit'), ['code' => $wrong])->assertRedirect(route('account-link.code'));
    $answers = [session('errors')->first('code')];

    $this->post(route('account-link.request.submit'), ['contact' => '+639000000000']);
    $this->post(route('account-link.code.submit'), ['code' => $code])->assertRedirect(route('account-link.code'));
    $answers[] = session('errors')->first('code');

    expect($answers[0])->not->toBe('')->and($answers[1])->toBe($answers[0])
        ->and(AccountToken::query()->sole()->failed_attempts)->toBe(1);

    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $fresh = $this->codes->sent[1]['code'];
    $this->travel(16)->minutes();
    $this->post(route('account-link.code.submit'), ['code' => $fresh])->assertRedirect(route('account-link.code'));

    expect(session('errors')->first('code'))->toBe($answers[0])->and(Auth::guard('web')->check())->toBeFalse();
});

it('kills the code after five wrong guesses, so the right one no longer works (R1.9)', function (): void {
    accountCodePerson();
    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $right = $this->codes->sent[0]['code'];
    $wrong = $right === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $guess) {
        $this->post(route('account-link.code.submit'), ['code' => $wrong])->assertSessionHasErrors('code');
    }

    $this->post(route('account-link.code.submit'), ['code' => $right])->assertRedirect(route('account-link.code'));

    expect(session('errors')->first('code'))->not->toBe('')->and(AccountToken::query()->count())->toBe(0);
});

it('refuses a weak password after the code was right, and the code is not used up (R1.9)', function (): void {
    accountCodePerson();
    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $this->post(route('account-link.code.submit'), ['code' => $this->codes->sent[0]['code']]);

    $this->post(route('account-link.code.password.submit'), ['password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors('password');

    expect(AccountToken::query()->sole()->used_at)->toBeNull();
    $this->get(route('account-link.code.password'))->assertOk();
});

it('sends the person back to the start when the code was replaced or went cold before the password (R1.9)', function (): void {
    accountCodePerson();
    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $this->post(route('account-link.code.submit'), ['code' => $this->codes->sent[0]['code']]);

    // Asking again cancels the code that was just typed.
    $this->post(route('account-link.request.submit'), ['contact' => '+639123456789']);
    $this->get(route('account-link.code.password'))->assertRedirect(route('account-link.request'));
    $this->post(route('account-link.code.password.submit'), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])
        ->assertRedirect(route('account-link.request'))
        ->assertSessionHasErrors('contact');

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('never lets a link be used as a code (R1.9, R1.17)', function (): void {
    [$user, $contact] = accountCodePerson();
    $link = AccountToken::create([
        'user_id' => $user->id, 'contact_id' => $contact->id, 'token_hash' => AccountToken::hash('a-link'),
        'expires_at' => now()->addMinutes(10), 'created_at' => now(),
    ]);

    expect(fn () => app(CompleteAccountLinkAction::class)->handleCode($link, 'my-own-pass-1', 'device-1'))->toThrow(InvalidAccountLink::class);
});
