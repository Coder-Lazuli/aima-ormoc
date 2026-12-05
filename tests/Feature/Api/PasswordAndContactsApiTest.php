<?php

use App\Actions\CompleteAccountLinkAction;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use App\Services\AccountLinks\AccountCodeSender;
use App\Services\AccountLinks\AccountLinkRequestService;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\Device\DeviceTrustService;
use Carbon\CarbonInterface;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

const PW_API_DEVICE = 'd7a1c3e5-2b4f-4960-8a1d-5e7f9b0c2d34';
const PW_API_OTHER_DEVICE = 'e8b2d4f6-3c50-4a71-9b2e-6f80a1c3d545';
const PW_API_GOOD_PASSWORD = 'N3w-Passw0rd!x';

final class PwApiRecordingLinkSender implements AccountLinkSender
{
    /** @var list<string> */
    public array $sentTo = [];

    /** @var list<string> */
    public array $urls = [];

    public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
    {
        $this->sentTo[] = $contact->contact;
        $this->urls[] = $url;
    }
}

final class PwApiRecordingCodeSender implements AccountCodeSender
{
    /** @var list<string> */
    public array $sentTo = [];

    public function send(User $user, Contact $contact, string $code, CarbonInterface $expiresAt): void
    {
        $this->sentTo[] = $contact->contact;
    }
}

beforeEach(function (): void {
    Cache::flush();
    Queue::fake([DeliverNotificationContact::class]);
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->links = new PwApiRecordingLinkSender;
    app()->instance(AccountLinkSender::class, $this->links);

    $this->codes = new PwApiRecordingCodeSender;
    app()->instance(AccountCodeSender::class, $this->codes);
});

/**
 * A signed-in donor with a verified email, signed in on two devices.
 *
 * @return array{0: User, 1: array<string, string>, 2: string}
 */
function pwApiDonor(string $email = 'donor@example.test'): array
{
    $user = User::factory()->create([
        'password' => bcrypt('Old-Passw0rd!x'),
        'status' => 'VERIFIED',
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    Contact::create([
        'contact' => $email,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    $headers = [];
    foreach ([PW_API_DEVICE, PW_API_OTHER_DEVICE] as $deviceId) {
        app(DeviceTrustService::class)->trust($user, $deviceId, 'ANDROID', "Phone {$deviceId}");
        $token = $user->createToken('donor-mobile-session');
        $token->accessToken->forceFill(['device_id' => $deviceId])->save();
        $headers[$deviceId] = ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => $deviceId];
    }

    return [$user, $headers[PW_API_DEVICE], $email];
}

function pwApiAuditCount(User $user, string $code): int
{
    return Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', $code))
        ->where('subject_id', $user->id)
        ->count();
}

// ---- Changing the password (R1.8) --------------------------------------------------------------------------------

it('changes the password, audits it, tells the donor, and signs out their other devices only (R1.8)', function (): void {
    [$user, $headers] = pwApiDonor();
    // Trusting the second device already told the donor about it (R1.6); count only what the change adds.
    $noticesBefore = Notification::query()->count();

    $this->withHeaders($headers)->postJson('/api/v1/donor/password', [
        'current_password' => 'Old-Passw0rd!x',
        'password' => PW_API_GOOD_PASSWORD,
        'password_confirmation' => PW_API_GOOD_PASSWORD,
    ])->assertOk();

    expect(Hash::check(PW_API_GOOD_PASSWORD, $user->fresh()->password))->toBeTrue()
        ->and(pwApiAuditCount($user, 'PASSWORD_CHANGED'))->toBe(1)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PASSWORD_CHANGED'))->first()->details)->toMatchArray(['trigger' => 'voluntary'])
        ->and(Notification::query()->count() - $noticesBefore)->toBe(1)
        ->and($user->tokens()->pluck('device_id')->all())->toBe([PW_API_DEVICE]);

    // This device stays signed in; the other one has to sign in again with the new password.
    $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk();
});

it('refuses a wrong current password and counts the guesses, five a minute (R1.8, web 10.3)', function (): void {
    [$user, $headers] = pwApiDonor();
    $attempt = fn (string $current) => $this->withHeaders($headers)->postJson('/api/v1/donor/password', [
        'current_password' => $current,
        'password' => PW_API_GOOD_PASSWORD,
        'password_confirmation' => PW_API_GOOD_PASSWORD,
    ]);

    foreach (range(1, 5) as $_) {
        $attempt('wrong')->assertStatus(422)->assertJsonValidationErrors('current_password');
    }

    // Used up: even the right password is refused for now.
    $attempt('Old-Passw0rd!x')->assertStatus(422);

    expect(Hash::check('Old-Passw0rd!x', $user->fresh()->password))->toBeTrue();
});

it('holds a new password to the system rule and to being different (R1.8)', function (string $new, string $confirmation): void {
    [$user, $headers] = pwApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/password', [
        'current_password' => 'Old-Passw0rd!x',
        'password' => $new,
        'password_confirmation' => $confirmation,
    ])->assertStatus(422)->assertJsonValidationErrors('password');

    expect(Hash::check('Old-Passw0rd!x', $user->fresh()->password))->toBeTrue()
        ->and(pwApiAuditCount($user, 'PASSWORD_CHANGED'))->toBe(0);
})->with([
    'too short' => ['Sh0rt!', 'Sh0rt!'],
    'no symbols' => ['Longpassword12', 'Longpassword12'],
    'not confirmed' => [PW_API_GOOD_PASSWORD, 'Something-Else1!'],
    'the same as now' => ['Old-Passw0rd!x', 'Old-Passw0rd!x'],
]);

// ---- Asking for a reset code (R1.9) ------------------------------------------------------------------------------

// The app is emailed a code to type; the web sends the same address a link, which is how the next test resets.
// ---- Asking for a reset link (R1.9) ------------------------------------------------------------------------------

it('emails the app a code at a donor\'s verified contact, not a link, and answers the same either way (R1.9)', function (): void {
    pwApiDonor('donor@example.test');

    $known = $this->postJson('/api/v1/auth/password-reset', ['contact' => 'Donor@Example.test']);
    $unknown = $this->postJson('/api/v1/auth/password-reset', ['contact' => 'nobody@example.test']);

    $known->assertStatus(202);
    $unknown->assertStatus(202);
    expect($unknown->json())->toBe($known->json())
        ->and($this->codes->sentTo)->toBe(['donor@example.test'])
        ->and($this->links->sentTo)->toBe([]);
});

it('sends no more than three codes an hour to one address, and never says so (R1.9)', function (): void {
    pwApiDonor('donor@example.test');

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/password-reset', ['contact' => 'donor@example.test'])->assertStatus(202);
    }

    expect($this->codes->sentTo)->toHaveCount(3);
});

it('signs the app out on every device when the password is reset from the emailed link (R1.9)', function (): void {
    [$user] = pwApiDonor('donor@example.test');

    // The web's request page sends an email address the link (the app is sent a code).
    app(AccountLinkRequestService::class)->request('donor@example.test', '127.0.0.1');
    $token = basename(parse_url($this->links->urls[0], PHP_URL_PATH));

    app(CompleteAccountLinkAction::class)->handle($token, PW_API_GOOD_PASSWORD, 'browser-device');

    expect(Hash::check(PW_API_GOOD_PASSWORD, $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
});

// ---- Contacts (R1.11) --------------------------------------------------------------------------------------------

it('lists only the donor\'s own contacts, and says which can be removed (R1.11)', function (): void {
    [$user, $headers] = pwApiDonor('donor@example.test');
    [, , $strangerEmail] = pwApiDonor('stranger@example.test');
    Contact::create([
        'contact' => '+639171234567',
        'kind' => 'PHONE_NUMBER',
        'claiming_user_id' => $user->id,
        'created_at' => now()->addMinute(),
        'verified_at' => null,
    ]);

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/contacts')->assertOk();

    expect(collect($response->json('data'))->pluck('contact')->all())->toBe(['+639171234567', 'donor@example.test'])
        ->and(json_encode($response->json()))->not->toContain($strangerEmail);

    // The only verified contact is the one that cannot go; an unverified one can.
    $byContact = collect($response->json('data'))->keyBy('contact');
    expect($byContact['donor@example.test']['can_remove'])->toBeFalse()
        ->and($byContact['+639171234567']['can_remove'])->toBeTrue()
        ->and($byContact['donor@example.test']['verified'])->toBeTrue();
});

it('removes a contact of their own, audited and told to the donor (R1.11)', function (): void {
    [$user, $headers] = pwApiDonor('donor@example.test');
    $second = Contact::create([
        'contact' => '+639171234567',
        'kind' => 'PHONE_NUMBER',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);
    $noticesBefore = Notification::query()->count();

    $this->withHeaders($headers)->deleteJson("/api/v1/donor/contacts/{$second->id}")->assertOk();

    expect($second->fresh()->claiming_user_id)->toBeNull()
        ->and(pwApiAuditCount($user, 'CONTACT_UNCLAIMED'))->toBe(1)
        ->and(Notification::query()->count() - $noticesBefore)->toBe(1);
});

it('will not remove the last verified contact (R1.11)', function (): void {
    [$user, $headers] = pwApiDonor('donor@example.test');
    $only = $user->contacts()->firstOrFail();

    $this->withHeaders($headers)->deleteJson("/api/v1/donor/contacts/{$only->id}")
        ->assertStatus(422)
        ->assertJsonValidationErrors('contact');

    expect($only->fresh()->claiming_user_id)->toBe($user->id);
});

it('will not remove someone else\'s contact, and does not say whether it exists (R1.11, R7.4)', function (): void {
    [, $headers] = pwApiDonor('donor@example.test');
    [$stranger] = pwApiDonor('stranger@example.test');
    $theirs = $stranger->contacts()->firstOrFail();

    $this->withHeaders($headers)->deleteJson("/api/v1/donor/contacts/{$theirs->id}")->assertNotFound();
    $this->withHeaders($headers)->deleteJson('/api/v1/donor/contacts/999999')->assertNotFound();

    expect($theirs->fresh()->claiming_user_id)->toBe($stranger->id);
});
