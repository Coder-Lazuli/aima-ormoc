<?php

use App\Jobs\DeliverNotificationContact;
use App\Models\AccountToken;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\AccountLinks\AccountCodeSender;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\Device\DeviceTrustService;
use Carbon\CarbonInterface;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

/*
| R1.9 / R1.17 / R1.21 — the app's Forgot password for a mobile number: a 6-digit code (a carrier may filter a link in
| a text), typed in two steps (the code, then the new password), on the same shared service the web's pages use. The
| device the donor is on is trusted at the end and the donor is signed in, as on the web, since a donor with only a
| mobile number has no email to sign in with.
*/

const PRC_DEVICE = 'a1b2c3d4-0e5f-4a6b-8c7d-9e0f1a2b3c4d';
const PRC_OTHER_DEVICE = 'b2c3d4e5-1f60-4b7c-9d8e-0f1a2b3c4d5e';
const PRC_NUMBER = '+639123456789';
const PRC_PASSWORD = 'N3w-Passw0rd!x';

beforeEach(function (): void {
    Cache::flush();
    Queue::fake([DeliverNotificationContact::class]);
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->codes = new class implements AccountCodeSender
    {
        /** @var list<array{contact: string, code: string}> */
        public array $sent = [];

        public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
        {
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

/** A donor whose only contact is a verified mobile number, signed in on another device. */
function prcDonor(string $number = PRC_NUMBER, bool $donor = true): User
{
    $user = User::factory()->create([
        'password' => bcrypt('Old-Passw0rd!x'),
        'status' => 'VERIFIED',
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);

    if ($donor) {
        DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    }

    Contact::create([
        'contact' => $number, 'kind' => 'PHONE_NUMBER', 'claiming_user_id' => $user->id,
        'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now(),
    ]);

    app(DeviceTrustService::class)->trust($user, PRC_OTHER_DEVICE, 'ANDROID', 'Old phone');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => PRC_OTHER_DEVICE])->save();

    return $user;
}

/** Asks for a code the way the app does and returns the one the (recording) sender was given. */
function prcAskForCode(string $number = PRC_NUMBER): string
{
    test()->postJson('/api/v1/auth/password-reset', ['contact' => $number])->assertStatus(202);

    return collect(test()->codes->sent)->last()['code'];
}

it('texts a mobile number a code, not a link, and says which it did (R1.9, R1.17)', function (): void {
    prcDonor();

    $response = $this->postJson('/api/v1/auth/password-reset', ['contact' => '0912 345 6789'])->assertStatus(202);

    expect($response->json('method'))->toBe('code')
        ->and($this->codes->sent)->toHaveCount(1)
        ->and($this->codes->sent[0]['contact'])->toBe(PRC_NUMBER)
        ->and($this->codes->sent[0]['code'])->toMatch('/^\d{6}$/')
        ->and($this->links->sent)->toBe([]);
});

const PRC_EMAIL = 'donor@example.test';

/** A donor whose only contact is a verified email address, signed in on another device. */
function prcEmailDonor(): User
{
    $user = prcDonor();
    Contact::query()->where('claiming_user_id', $user->id)->delete();
    Contact::create([
        'contact' => PRC_EMAIL, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id,
        'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now(),
    ]);

    return $user;
}

it('emails an email address a code, not a link, and says which it did, so the app can ask for it (R1.9, R1.17)', function (): void {
    prcEmailDonor();

    $response = $this->postJson('/api/v1/auth/password-reset', ['contact' => 'Donor@Example.test'])->assertStatus(202);

    expect($response->json('method'))->toBe('code')
        ->and($this->codes->sent)->toHaveCount(1)
        ->and($this->codes->sent[0]['contact'])->toBe(PRC_EMAIL)
        ->and($this->codes->sent[0]['code'])->toMatch('/^\d{6}$/')
        ->and($this->links->sent)->toBe([]);
});

it('takes the emailed code, then the new password, signs the donor in and trusts the device (R1.9, R1.17)', function (): void {
    $user = prcEmailDonor();
    $this->postJson('/api/v1/auth/password-reset', ['contact' => PRC_EMAIL])->assertStatus(202);
    $code = collect($this->codes->sent)->last()['code'];

    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => 'DONOR@example.test', 'code' => $code])
        ->assertOk()
        ->json('proof');

    $response = $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof, 'password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => PRC_DEVICE,
    ])->assertOk();

    expect($response->json('access_token'))->toBeString()
        ->and(Hash::check(PRC_PASSWORD, $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(1)
        ->and($user->tokens()->first()->device_id)->toBe(PRC_DEVICE)
        ->and($user->fresh()->trustedDevices()->where('device_id', PRC_DEVICE)->exists())->toBeTrue();
});

it('answers an email address with no account exactly as one with an account (R1.9)', function (): void {
    prcEmailDonor();

    $known = $this->postJson('/api/v1/auth/password-reset', ['contact' => PRC_EMAIL]);
    $unknown = $this->postJson('/api/v1/auth/password-reset', ['contact' => 'nobody@example.test']);

    expect($unknown->getStatusCode())->toBe($known->getStatusCode())
        ->and($unknown->json())->toBe($known->json())
        ->and($this->codes->sent)->toHaveCount(1);
});

it('refuses a wrong code for an email address like one for a number, and kills it after five guesses (R1.9)', function (): void {
    prcEmailDonor();
    $this->postJson('/api/v1/auth/password-reset', ['contact' => PRC_EMAIL])->assertStatus(202);
    $code = collect($this->codes->sent)->last()['code'];
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_EMAIL, 'code' => $wrong])->assertStatus(422);
    }

    $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_EMAIL, 'code' => $code])->assertStatus(422);
});

it('sends an email address no code when it is not a contact the donor may be sent one at (R1.21)', function (): void {
    $user = prcEmailDonor();
    // The donor has a verified email, so an unproven one never redirects a code.
    Contact::create([
        'contact' => 'extra@example.test', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id,
        'user_claimed_at' => now(), 'created_at' => now(),
    ]);

    $this->postJson('/api/v1/auth/password-reset', ['contact' => 'extra@example.test'])->assertStatus(202);

    expect($this->codes->sent)->toBe([])->and($this->links->sent)->toBe([]);
});

it('answers a number with no account exactly as one with an account (R1.9)', function (): void {
    prcDonor();

    $known = $this->postJson('/api/v1/auth/password-reset', ['contact' => PRC_NUMBER]);
    $unknown = $this->postJson('/api/v1/auth/password-reset', ['contact' => '+639987654321']);

    expect($unknown->getStatusCode())->toBe($known->getStatusCode())
        ->and($unknown->json())->toBe($known->json())
        ->and($this->codes->sent)->toHaveCount(1);
});

it('takes the right code, then the new password, signs the donor in and trusts the device (R1.9, R1.17)', function (): void {
    $user = prcDonor();
    $code = prcAskForCode();

    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])
        ->assertOk()
        ->json('proof');

    // The password is not changed by the code alone.
    expect($proof)->toBeString()->not->toBe('')
        ->and(Hash::check('Old-Passw0rd!x', $user->fresh()->password))->toBeTrue();

    $response = $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof,
        'password' => PRC_PASSWORD,
        'password_confirmation' => PRC_PASSWORD,
        'device_id' => PRC_DEVICE,
    ])->assertOk();

    expect($response->json('token_type'))->toBe('Bearer')
        ->and($response->json('access_token'))->toBeString()
        ->and(Hash::check(PRC_PASSWORD, $user->fresh()->password))->toBeTrue()
        // The other device is signed out; only the new session is left (R1.9).
        ->and($user->tokens()->count())->toBe(1)
        ->and($user->tokens()->first()->device_id)->toBe(PRC_DEVICE)
        ->and($user->fresh()->trustedDevices()->where('device_id', PRC_DEVICE)->exists())->toBeTrue()
        ->and(Contact::query()->where('contact', PRC_NUMBER)->first()->verified_at)->not->toBeNull()
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'PASSWORD_RESET_COMPLETED'))
            ->where('details->method', 'code')->exists())->toBeTrue();
});

it('lets a code be used once: the proof does not work again (R1.9)', function (): void {
    prcDonor();
    $code = prcAskForCode();
    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->json('proof');
    $body = ['proof' => $proof, 'password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => PRC_DEVICE];

    $this->postJson('/api/v1/auth/password-reset/password', $body)->assertOk();
    $this->postJson('/api/v1/auth/password-reset/password', [...$body, 'password' => 'An0ther-Passw0rd!y', 'password_confirmation' => 'An0ther-Passw0rd!y'])
        ->assertStatus(422);
    $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->assertStatus(422);
});

it('does not use up the code when the new password is too weak (R1.9)', function (): void {
    $user = prcDonor();
    $code = prcAskForCode();
    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->json('proof');

    $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof, 'password' => 'short', 'password_confirmation' => 'short', 'device_id' => PRC_DEVICE,
    ])->assertStatus(422)->assertJsonValidationErrors('password');

    expect(Hash::check('Old-Passw0rd!x', $user->fresh()->password))->toBeTrue();

    $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof, 'password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => PRC_DEVICE,
    ])->assertOk();
});

it('gives one answer to a wrong code, a number with no account and a donor with no code, and kills a code after five wrong guesses (R1.9)', function (): void {
    prcDonor();
    $code = prcAskForCode();
    $wrong = $code === '000000' ? '111111' : '000000';

    $unknown = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => '+639987654321', 'code' => $wrong]);
    $first = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $wrong]);

    $first->assertStatus(422);
    expect($unknown->getStatusCode())->toBe(422)
        ->and($unknown->json())->toBe($first->json());

    foreach (range(1, 4) as $_) {
        $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $wrong])->assertStatus(422);
    }

    // Five wrong guesses killed the code: the right one no longer works.
    $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->assertStatus(422);
});

it('refuses a code after its fifteen minutes and a proof after the code has expired (R1.9)', function (): void {
    prcDonor();
    $code = prcAskForCode();
    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->json('proof');

    $this->travel(16)->minutes();

    $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->assertStatus(422);
    $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof, 'password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => PRC_DEVICE,
    ])->assertStatus(422);
});

it('refuses a made-up proof, and one cut from another code (R1.9)', function (): void {
    prcDonor();
    $body = ['password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => PRC_DEVICE];

    $this->postJson('/api/v1/auth/password-reset/password', [...$body, 'proof' => 'not-a-proof'])->assertStatus(422);
    $this->postJson('/api/v1/auth/password-reset/password', [...$body, 'proof' => encrypt('1|'.now()->addMinutes(5)->timestamp)])->assertStatus(422);
    expect(AccountToken::query()->whereNotNull('used_at')->count())->toBe(0);
});

it('asking again cancels the earlier code, so its proof dies with it (R1.9)', function (): void {
    prcDonor();
    $first = prcAskForCode();
    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $first])->json('proof');

    prcAskForCode();

    $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof, 'password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => PRC_DEVICE,
    ])->assertStatus(422);
});

it('does not sign a person with no donor account into the donor app, and says nothing different (R1.9, R2.1)', function (): void {
    $staff = prcDonor('+639111111111', donor: false);
    $code = prcAskForCode('+639111111111');

    $unknown = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => '+639987654321', 'code' => '123456']);
    $response = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => '+639111111111', 'code' => $code]);

    expect($response->getStatusCode())->toBe(422)
        ->and($response->json())->toBe($unknown->json())
        ->and(Hash::check('Old-Passw0rd!x', $staff->fresh()->password))->toBeTrue();
});

it('needs the device the donor is on, as a UUID, to finish (R1.13)', function (): void {
    prcDonor();
    $code = prcAskForCode();
    $proof = $this->postJson('/api/v1/auth/password-reset/code', ['contact' => PRC_NUMBER, 'code' => $code])->json('proof');

    $this->postJson('/api/v1/auth/password-reset/password', [
        'proof' => $proof, 'password' => PRC_PASSWORD, 'password_confirmation' => PRC_PASSWORD, 'device_id' => 'my-phone',
    ])->assertStatus(422)->assertJsonValidationErrors('device_id');
});
