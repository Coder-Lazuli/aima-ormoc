<?php

use App\Actions\BlockProfileAction;
use App\Actions\CompleteAccountLinkAction;
use App\Actions\UpdateDonorAccountStatusAction;
use App\Enums\DonorAccountStatus;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Jobs\DeliverNotificationContact;
use App\Models\AccountToken;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\AccountLinks\AccountCodeSender;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AccountLinks\LogAccountLinkSender;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    $this->sender = new class implements AccountLinkSender
    {
        /** @var list<array{contact: string, url: string}> */
        public array $sent = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->sent[] = ['contact' => $contact->contact, 'url' => $url];
        }
    };
    app()->instance(AccountLinkSender::class, $this->sender);
});

/**
 * An account that exists but has not been activated yet.
 *
 * @return array{0: User, 1: Contact}
 */
function pendingAccount(string $email = 'new.person@example.com'): array
{
    $user = User::factory()->withAppAdmin()->create([
        'password' => Str::random(40),
        'status' => 'UNVERIFIED',
        'verified_at' => null,
        'require_pw_change' => false,
        'activation_pending' => true,
    ]);

    $contact = Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    return [$user, $contact];
}

/**
 * A working account with a verified contact, as after setting a first password.
 *
 * @return array{0: User, 1: Contact}
 */
function activeAccount(string $email = 'active.person@example.com'): array
{
    $user = User::factory()->withAppAdmin()->create(['password' => 'old-password-1', 'status' => 'VERIFIED', 'verified_at' => now(), 'require_pw_change' => false]);

    $contact = Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    return [$user, $contact];
}

function linkToken(string $url): string
{
    return basename(parse_url($url, PHP_URL_PATH));
}

function sendLinkFor(User $user, Contact $contact): string
{
    app(AccountLinkService::class)->send($user, $contact);

    return linkToken(test()->sender->sent[array_key_last(test()->sender->sent)]['url']);
}

it('shows the set-password form for a valid password reset link without using it up (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    // Opened twice, as a mail scanner and then the person would.
    $this->get(route('account-link.reset', $token))->assertOk()->assertSee('Set your password')->assertSee('new.person@example.com');
    $this->get(route('account-link.reset', $token))->assertOk();

    expect(AccountToken::query()->whereNotNull('used_at')->count())->toBe(0);
});

it('activates the account, trusts the browser, signs the person in on their panel (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $response = $this->post(route('account-link.reset.submit', $token), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1']);

    $response->assertRedirect(Filament::getPanel('admin')->getUrl())->assertCookie('device_id');

    expect(Auth::guard('web')->id())->toBe($user->id);

    $user->refresh();
    $contact->refresh();

    expect(Hash::check('my-own-pass-1', $user->password))->toBeTrue()
        ->and($user->activation_pending)->toBeFalse()
        ->and($user->require_pw_change)->toBeFalse()
        ->and($user->status->value)->toBe('VERIFIED')
        ->and($user->verified_at)->not->toBeNull()
        ->and($contact->verified_at)->not->toBeNull()
        ->and(UserTrustedDevice::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(AccountToken::query()->firstOrFail()->used_at)->not->toBeNull()
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_COMPLETED'))->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('works once (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);
    $payload = ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'];

    $this->post(route('account-link.reset.submit', $token), $payload)->assertRedirect();
    $this->post(route('account-link.reset.submit', $token), $payload)->assertStatus(410);
    $this->get(route('account-link.reset', $token))->assertStatus(410)->assertSee('This link can');
});

it('expires the link after 24 hours while there is no password yet (R1.17, R1.21)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $this->travel(23)->hours();
    $this->get(route('account-link.reset', $token))->assertOk();

    $this->travel(2)->hours();
    $this->get(route('account-link.reset', $token))->assertStatus(410);
    $this->post(route('account-link.reset.submit', $token), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])->assertStatus(410);
});

it('expires a password-reset link after 15 minutes (R1.9)', function (): void {
    [$user, $contact] = activeAccount();
    $token = sendLinkFor($user, $contact);

    $this->travel(14)->minutes();
    $this->get(route('account-link.reset', $token))->assertOk()->assertSee('Choose a new password');

    $this->travel(2)->minutes();
    $this->get(route('account-link.reset', $token))->assertStatus(410);
});

it('stops working earlier links when a new one is issued (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $first = sendLinkFor($user, $contact);
    $second = sendLinkFor($user, $contact);

    $this->get(route('account-link.reset', $first))->assertStatus(410);
    $this->get(route('account-link.reset', $second))->assertOk();
});

it('requires ten characters with letters, numbers and symbols (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    foreach (['Short1!', 'onlyletterslong', 'letters-and-symbols', 'abcdef12345678', '1234567890!!'] as $weak) {
        $this->post(route('account-link.reset.submit', $token), ['password' => $weak, 'password_confirmation' => $weak])
            ->assertSessionHasErrors('password');
    }

    expect($user->fresh()->activation_pending)->toBeTrue();

    $this->post(route('account-link.reset.submit', $token), ['password' => 'Abcdef123!', 'password_confirmation' => 'Abcdef123!'])
        ->assertSessionHasNoErrors();
});

it('lands a person with several roles on the least privileged one (R1.17)', function (): void {
    [$user, $contact] = activeAccount();
    DonorAccount::factory()->create(['user_id' => $user->id]);
    $token = sendLinkFor($user, $contact);

    $this->post(route('account-link.reset.submit', $token), ['password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])
        ->assertRedirect(Filament::getPanel('donor')->getUrl());

    expect(Auth::guard('donor')->id())->toBe($user->id);
});

it('refuses a mismatched or short password and leaves the link usable (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $this->from(route('account-link.reset', $token))
        ->post(route('account-link.reset.submit', $token), ['password' => 'my-own-pass-1', 'password_confirmation' => 'different'])
        ->assertSessionHasErrors('password');

    $this->post(route('account-link.reset.submit', $token), ['password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors('password');

    expect($user->fresh()->activation_pending)->toBeTrue();
    $this->get(route('account-link.reset', $token))->assertOk();
});

it('lets a person correct the password several times without being turned away (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    // The page and the submit are limited together with the outer limit; six wrong tries and the page between
    // them must stay under it.
    foreach (range(1, 6) as $attempt) {
        $this->get(route('account-link.reset', $token))->assertOk();
        $this->post(route('account-link.reset.submit', $token), ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
    }
});

it('shows a real failure while finishing a link as an error, not as an expired link (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $this->mock(CompleteAccountLinkAction::class)
        ->shouldReceive('handle')->andThrow(new RuntimeException('Unknown audit action code [DEVICE_TRUSTED].'));

    $this->post(route('account-link.reset.submit', $token), ['password' => 'my-own-pass-1!A', 'password_confirmation' => 'my-own-pass-1!A'])
        ->assertStatus(500);
});

it('refuses a link whose contact has been claimed by someone else since (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $contact->update(['claiming_user_id' => User::factory()->create()->id]);

    $this->get(route('account-link.reset', $token))->assertStatus(410);
});

it('does not sign in anyone when no role of theirs can be entered, and refuses the link (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $user->appAdminAccount->update(['suspended' => true]);

    $this->get(route('account-link.reset', $token))->assertStatus(410);
    $this->post(route('account-link.reset.submit', $token), ['password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])->assertStatus(410);

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and($user->fresh()->activation_pending)->toBeTrue();
});

it('revokes every unused link when the profile is blocked (R1.17)', function (): void {
    [$user, $contact] = activeAccount();
    sendLinkFor($user, $contact);
    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);

    app(BlockProfileAction::class)->handle($user->profile);

    expect(AccountToken::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('revokes links when the last usable role is suspended but keeps them while another remains (R1.17)', function (): void {
    [$user, $contact] = activeAccount();
    DonorAccount::factory()->create(['user_id' => $user->id]);
    sendLinkFor($user, $contact);

    $user->appAdminAccount->update(['suspended' => true]);
    app(AccountLinkService::class)->revokeIfLockedOut($user);
    expect(AccountToken::query()->where('user_id', $user->id)->count())->toBe(1);

    app(UpdateDonorAccountStatusAction::class)->handle($user->donorAccount()->first(), DonorAccountStatus::Suspended);
    expect(AccountToken::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses a link for a blocked profile (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $user->profile->update(['block_status' => 'BLOCKED']);

    $this->get(route('account-link.reset', $token))->assertStatus(410);
});

it('only works for the contact it was sent to, which must still be one a link may go to (R1.21)', function (): void {
    [$user, $unverified] = pendingAccount('typo@example.com');
    $token = sendLinkFor($user, $unverified);

    $this->get(route('account-link.reset', $token))->assertOk();

    // The person gains a verified contact: unproven ones no longer qualify, so the old link stops.
    Contact::create(['contact' => 'proven@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $this->get(route('account-link.reset', $token))->assertStatus(410);
});

it('rejects a token that was never issued (R1.17)', function (): void {
    $this->get(route('account-link.reset', 'forged-token-value'))->assertStatus(410);
});

it('stores only the hash of a link token (R1.17)', function (): void {
    [$user, $contact] = pendingAccount();
    $token = sendLinkFor($user, $contact);

    $row = AccountToken::query()->firstOrFail();

    expect($row->token_hash)->toBe(hash('sha256', $token))
        ->and(strlen($token))->toBeGreaterThanOrEqual(43)
        ->and(json_encode($row->getAttributes()))->not->toContain($token);
});

it('resets a password from a reset link, notifies the user and trusts the browser (R1.9)', function (): void {
    [$user, $contact] = activeAccount();
    $token = sendLinkFor($user, $contact);

    $this->post(route('account-link.reset.submit', $token), ['password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])
        ->assertRedirect(Filament::getPanel('admin')->getUrl())
        ->assertCookie('device_id');

    expect(Auth::guard('web')->id())->toBe($user->id)
        ->and(Hash::check('brand-new-pass-1', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->require_pw_change)->toBeFalse()
        ->and(UserTrustedDevice::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_REQUESTED'))->count())->toBe(1)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_COMPLETED'))->count())->toBe(1)
        ->and(Notification::query()->get()->filter(fn ($n) => $n->type()->value('code') === 'PASSWORD_RESET_COMPLETED')->count())->toBe(1);

    // spent
    $this->get(route('account-link.reset', $token))->assertStatus(410);
});

it('sends the same link to an account with no password yet and to one that has one (R1.9, R1.21)', function (): void {
    [$pending, $pendingContact] = pendingAccount('waiting@example.com');
    [$active, $activeContact] = activeAccount('working@example.com');

    $this->post(route('account-link.request.submit'), ['contact' => 'waiting@example.com'])->assertOk();
    $this->post(route('account-link.request.submit'), ['contact' => 'working@example.com'])->assertOk();

    expect(collect($this->sender->sent)->pluck('contact')->all())->toBe(['waiting@example.com', 'working@example.com']);
});

it('only sends to the verified contacts when the person has any, whatever their password (R1.21)', function (): void {
    [$user, $unverified] = pendingAccount('typo@example.com');
    $verified = Contact::create(['contact' => 'proven@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    $links = app(AccountLinkService::class);

    expect($links->eligibleContacts($user)->pluck('contact')->all())->toBe(['proven@example.com']);

    $this->post(route('account-link.request.submit'), ['contact' => 'typo@example.com'])->assertOk();
    expect($this->sender->sent)->toBe([]);

    $this->post(route('account-link.request.submit'), ['contact' => 'proven@example.com'])->assertOk();
    expect(collect($this->sender->sent)->pluck('contact')->all())->toBe(['proven@example.com']);

    expect(fn () => $links->send($user, $unverified))->toThrow(ValidationException::class);
});

it('sends to any contact the person holds when none of them is verified (R1.21)', function (): void {
    $user = User::factory()->withAppAdmin()->create(['password' => 'old-password-1', 'status' => 'UNVERIFIED', 'verified_at' => null]);
    $a = Contact::create(['contact' => 'a@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    $b = Contact::create(['contact' => 'b@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    expect(app(AccountLinkService::class)->eligibleContacts($user)->pluck('contact')->all())->toBe(['a@example.com', 'b@example.com']);

    // Opening the link proves the contact and makes the person verified.
    $token = sendLinkFor($user, $b);
    $this->post(route('account-link.reset.submit', $token), ['password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])->assertRedirect();

    expect($b->fresh()->verified_at)->not->toBeNull()
        ->and($a->fresh()->verified_at)->toBeNull()
        ->and($user->fresh()->status->value)->toBe('VERIFIED');
});
it('answers the same way whether or not the contact belongs to an account (R1.9)', function (): void {
    [$user, $contact] = activeAccount('real@example.com');

    $known = $this->post(route('account-link.request.submit'), ['contact' => 'real@example.com'])->assertOk()->getContent();
    $unknown = $this->post(route('account-link.request.submit'), ['contact' => 'nobody@example.com'])->assertOk()->getContent();

    $strip = fn (string $html): string => preg_replace('/<input[^>]*name="_token"[^>]*>|value="[^"]*"/', '', $html);

    expect($strip($known))->toBe($strip($unknown))
        ->and($known)->toContain('If this email belongs to an account that can use a link')
        ->and($this->sender->sent)->toHaveCount(1);
});

it('does not send a reset link to an unverified contact of a verified account (R1.9)', function (): void {
    [$user, $contact] = activeAccount('verified@example.com');
    Contact::create(['contact' => 'extra@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    $this->post(route('account-link.request.submit'), ['contact' => 'extra@example.com'])->assertOk();

    expect($this->sender->sent)->toBeEmpty();
});

it('limits link requests per contact (R1.9)', function (): void {
    [$user, $contact] = activeAccount('busy@example.com');

    foreach (range(1, 5) as $_) {
        $this->post(route('account-link.request.submit'), ['contact' => 'busy@example.com'])->assertOk();
    }

    expect($this->sender->sent)->toHaveCount(3);
});

it('understands a mobile number written in any form on the request page, and sends it a code, not a link (R1.9)', function (): void {
    $codes = new class implements AccountCodeSender
    {
        /** @var list<string> */
        public array $sent = [];

        public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
        {
            $this->sent[] = $contact->contact;
        }
    };
    app()->instance(AccountCodeSender::class, $codes);

    $user = User::factory()->withAppAdmin()->create(['status' => 'VERIFIED', 'verified_at' => now(), 'activation_pending' => false]);
    Contact::create(['contact' => '+639123456789', 'kind' => 'PHONE_NUMBER', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $this->post(route('account-link.request.submit'), ['contact' => '0912 345 6789'])->assertRedirect(route('account-link.code'));

    expect($codes->sent)->toBe(['+639123456789'])->and($this->sender->sent)->toBeEmpty();
});

it('shows "Forgot password?" on every panel sign-in and forwards it to the link request page (R1.9)', function (string $panel): void {
    $panel = Filament::getPanel($panel);

    $this->get($panel->getLoginUrl())->assertOk()->assertSee('Forgot password?');
    $this->get($panel->getRequestPasswordResetUrl())->assertRedirect(route('account-link.request', ['panel' => $panel->getId()]));
})->with(['admin', 'facility', 'donor']);

it('offers a way back to the sign-in the person came from (R1.9)', function (string $panel): void {
    $login = Filament::getPanel($panel)->getLoginUrl();

    $this->get(route('account-link.request', ['panel' => $panel]))
        ->assertOk()
        ->assertSee('Back to sign in')
        ->assertSee('href="'.$login.'"', false);

    // The sent confirmation keeps it, so the person is not stranded after submitting.
    $this->post(route('account-link.request.submit'), ['contact' => 'nobody@example.com', 'panel' => $panel])
        ->assertOk()
        ->assertSee('we have sent one')
        ->assertSee('href="'.$login.'"', false);
})->with(['admin', 'facility', 'donor']);

it('never reflects a missing or untrusted panel value into the page (R1.9)', function (?string $panel): void {
    $this->get(route('account-link.request', array_filter(['panel' => $panel])))
        ->assertOk()
        ->assertDontSee('Back to sign in')
        ->assertDontSee('evil.example', false);
})->with([null, 'unknown', 'https://evil.example/']);

it('lets a donor with a password request a link from the donor sign-in and reset it (R1.9, R2.1)', function (): void {
    [$user, $contact] = donorOnlyAccount('active.donor@example.com', 'ACTIVE');

    $this->get(Filament::getPanel('donor')->getRequestPasswordResetUrl())
        ->assertRedirect(route('account-link.request', ['panel' => 'donor']));

    $this->post(route('account-link.request.submit'), ['contact' => $contact->contact, 'panel' => 'donor'])->assertOk();

    expect($this->sender->sent)->toHaveCount(1);

    $token = linkToken($this->sender->sent[0]['url']);

    $this->post(route('account-link.reset.submit', $token), ['password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])
        ->assertRedirect(Filament::getPanel('donor')->getUrl());

    expect(Hash::check('brand-new-pass-1', $user->fresh()->password))->toBeTrue()
        ->and(Auth::guard('donor')->id())->toBe($user->id);
});

it('writes the link to the log in development and refuses to in production (R1.17)', function (): void {
    [$user, $contact] = pendingAccount('logged@example.com');
    $log = new LogAccountLinkSender;

    Log::shouldReceive('info')->once()->withArgs(fn (string $message): bool => str_contains($message, '/password/reset/abc') && str_contains($message, 'logged@example.com'));
    $log->send($user, $contact, url('/password/reset/abc'), now()->addDay());

    $original = app()['env'];
    app()['env'] = 'production';

    try {
        expect(fn () => $log->send($user, $contact, url('/password/reset/abc'), now()->addDay()))
            ->toThrow(RuntimeException::class, 'must not be used in production');
    } finally {
        app()['env'] = $original;
    }
});
it('lets staff send the link again, cancelling the earlier one, audited with the staff member (R1.17, R1.18)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$user, $contact] = pendingAccount('resend@example.com');
    $first = sendLinkFor($user, $contact);

    Livewire::test(ListAccounts::class)
        ->callTableAction('sendLink', $user->profile)
        ->assertHasNoTableActionErrors();

    expect($this->sender->sent)->toHaveCount(2);

    $this->get(route('account-link.reset', $first))->assertStatus(410);
    $this->get(route('account-link.reset', linkToken($this->sender->sent[1]['url'])))->assertOk();

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_REQUESTED'))->latest('id')->firstOrFail();

    expect($audit->details['first_password'])->toBeTrue()
        ->and($audit->details['by_staff'])->toBeTrue()
        ->and($audit->actor_id)->toBe($admin->id);
});
it('lets staff send a reset link to a verified account, audited as the staff member (R1.9, R1.18)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$user] = activeAccount('verified.person@example.com');

    Livewire::test(ListAccounts::class)->callTableAction('sendLink', $user->profile);

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_RESET_REQUESTED'))->latest('id')->firstOrFail();

    expect($this->sender->sent)->toHaveCount(1)
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->details['by_staff'])->toBeTrue();
});
it('cannot be used to sign in before a first password is set (R1.17)', function (): void {
    [$user, $contact] = pendingAccount('locked@example.com');

    expect(Hash::check('', $user->password))->toBeFalse()
        ->and(Hash::check('password', $user->password))->toBeFalse()
        ->and($user->activation_pending)->toBeTrue();
});

function donorOnlyAccount(string $email, string $status): array
{
    $user = User::factory()->create(['password' => 'old-password-1', 'status' => 'VERIFIED', 'verified_at' => now(), 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => $status]);
    $contact = Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    return [$user->fresh(), $contact];
}

it('signs a self-deactivated donor in after a reset and holds them on the reactivation page (R2.1, R1.9)', function (): void {
    [$user, $contact] = donorOnlyAccount('deactivated.donor@example.com', 'DEACTIVATED');
    $token = sendLinkFor($user, $contact);

    $this->post(route('account-link.reset.submit', $token), ['password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])
        ->assertRedirect(Filament::getPanel('donor')->getUrl());

    expect(Hash::check('brand-new-pass-1', $user->fresh()->password))->toBeTrue()
        ->and(Auth::guard('donor')->id())->toBe($user->id)
        ->and($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);
});

it('does not honour a link for a suspended donor (R2.1)', function (): void {
    [$user, $contact] = donorOnlyAccount('suspended.donor@example.com', 'SUSPENDED');
    $token = sendLinkFor($user, $contact);

    $this->get(route('account-link.reset', $token))->assertStatus(410);
});

it('lets staff pick which verified contact the link goes to (R1.21)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$user, $first] = activeAccount('first@example.com');
    $second = Contact::create(['contact' => 'second@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    Livewire::test(ListAccounts::class)
        ->callTableAction('sendLink', $user->profile, ['contact_id' => $second->id])
        ->assertHasNoTableActionErrors();

    expect(collect($this->sender->sent)->pluck('contact')->all())->toBe(['second@example.com']);
});

it('refuses a contact outside the ones a link may go to, even if the browser sends it (R1.21)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    [$user] = activeAccount('proven@example.com');
    $unproven = Contact::create(['contact' => 'unproven@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    Livewire::test(ListAccounts::class)
        ->callTableAction('sendLink', $user->profile, ['contact_id' => $unproven->id]);

    expect($this->sender->sent)->toBe([])
        ->and(AccountToken::query()->count())->toBe(0);
});

it('offers every contact when none is verified, and names the one contact when there is only one (R1.21)', function (): void {
    $links = app(AccountLinkService::class);

    $user = User::factory()->withAppAdmin()->create(['password' => 'old-password-1']);
    Contact::create(['contact' => 'a@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    expect($links->eligibleContacts($user)->count())->toBe(1);

    Contact::create(['contact' => 'b@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    expect($links->eligibleContacts($user)->pluck('contact')->all())->toBe(['a@example.com', 'b@example.com']);

    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListAccounts::class)
        ->mountTableAction('sendLink', $user->profile)
        ->assertTableActionDataSet(['contact_id' => $user->contacts()->orderBy('id')->value('id')]);
});

it('limits how many links one staff member sends to one contact an hour, without touching other staff (R1.17)', function (): void {
    [$user, $contact] = pendingAccount('limited@example.com');
    $links = app(AccountLinkService::class);
    $staffA = User::factory()->withAppAdmin()->create();
    $staffB = User::factory()->withAppAdmin()->create();

    foreach (range(1, 3) as $i) {
        $links->send($user, $contact, $staffA);
    }

    expect(fn () => $links->send($user, $contact, $staffA))->toThrow(ValidationException::class, 'too many links to this contact')
        ->and($this->sender->sent)->toHaveCount(3);

    // Another staff member has an allowance of their own, and the limit lifts after an hour.
    $links->send($user, $contact, $staffB);
    expect($this->sender->sent)->toHaveCount(4);

    $this->travel(61)->minutes();
    $links->send($user, $contact, $staffA);

    expect($this->sender->sent)->toHaveCount(5);
});

it('limits how many links one staff member sends in all in an hour (R1.17)', function (): void {
    $links = app(AccountLinkService::class);
    $staff = User::factory()->withAppAdmin()->create();

    foreach (range(1, (int) config('account-links.staff_per_hour')) as $i) {
        [$user, $contact] = pendingAccount("person{$i}@example.com");
        $links->send($user, $contact, $staff);
    }

    [$user, $contact] = pendingAccount('over.the.cap@example.com');

    expect(fn () => $links->send($user, $contact, $staff))->toThrow(ValidationException::class, 'too many links in the last hour')
        ->and($this->sender->sent)->toHaveCount((int) config('account-links.staff_per_hour'));
});

it('keeps a person\'s own requests and the staff limit apart, and counts only links that went out (R1.9, R1.17)', function (): void {
    [$user, $contact] = pendingAccount('apart@example.com');
    $links = app(AccountLinkService::class);
    $staff = User::factory()->withAppAdmin()->create();

    // A refused send (a contact the link may not go to) uses none of the allowance.
    $other = Contact::create(['contact' => 'not.theirs@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => User::factory()->create()->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    expect(fn () => $links->send($user, $other, $staff))->toThrow(ValidationException::class, 'cannot be sent');

    foreach (range(1, 3) as $i) {
        $links->send($user, $contact, $staff);
    }

    // The staff limit is used up, yet the person can still ask for a link themselves.
    $this->post(route('account-link.request.submit'), ['contact' => 'apart@example.com'])->assertOk();

    expect($this->sender->sent)->toHaveCount(4);
});

it('shows the staff member why a link was not sent when they hit the limit (R1.17)', function (): void {
    $staff = User::factory()->withAppAdmin()->create();
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    [$user, $contact] = pendingAccount('screen@example.com');

    foreach (range(1, 3) as $i) {
        Livewire::test(ListAccounts::class)->callTableAction('sendLink', $user->profile, ['contact_id' => $contact->id]);
    }

    Livewire::test(ListAccounts::class)
        ->callTableAction('sendLink', $user->profile, ['contact_id' => $contact->id])
        ->assertNotified('The link was not sent');

    expect($this->sender->sent)->toHaveCount(3);
});

it('does not count the first link at registration, so registering is not capped (R1.17)', function (): void {
    $links = app(AccountLinkService::class);
    $staff = User::factory()->withAppAdmin()->create();

    foreach (range(1, 25) as $i) {
        [$user, $contact] = pendingAccount("registered{$i}@example.com");
        $links->send($user, $contact, $staff, registration: true);
    }

    // None of those used the allowance: the staff member can still resend to someone.
    [$user, $contact] = pendingAccount('resend.after@example.com');
    $links->send($user, $contact, $staff);

    expect($this->sender->sent)->toHaveCount(26);
});

it('follows the browser-stored theme the panels use, not only the device setting (R1.9)', function (): void {
    // No browser in this suite: assert the stored-theme contract loosely instead of
    // pinning exact JavaScript or CSS formatting. The script must read the stored
    // theme, apply it to the document element, and fall back to the device only
    // when nothing is stored — the same choice the panels make.
    $html = $this->get(route('account-link.request'))->assertOk()->getContent();

    expect($html)
        ->toMatch('/localStorage\s*\.\s*getItem\s*\(\s*[\'"]theme[\'"]\s*\)/')
        ->toMatch('/classList\s*\.\s*add\s*\(/')
        ->toMatch('/prefers-color-scheme\s*:\s*dark/')
        ->toMatch('/:not\s*\(\s*\.light\s*\)/')
        ->toMatch('/:root\s*\.dark/');
});
