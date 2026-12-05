<?php

use App\Enums\AccountRole;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\LoginOtpChallenge;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Auth\LoginChallengeService;
use App\Services\Device\DeviceTrustService;
use App\Services\Otp\OtpSender;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

final class FakeOtpSender implements OtpSender
{
    /** @var list<array{code: string, expiresAt: DateTimeInterface}> */
    public array $sent = [];

    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        $this->sent[] = ['code' => $code, 'expiresAt' => $expiresAt];
    }
}

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    AuditActionType::updateOrCreate(
        ['code' => 'DEVICE_TRUSTED'],
        [
            'category' => 'security',
            'description' => 'A user device passed its OTP challenge and is now trusted.',
            'active' => true,
            'contains_personal_info' => true,
        ],
    );
    AuditActionType::updateOrCreate(
        ['code' => 'DEVICE_REVOKED'],
        [
            'category' => 'security',
            'description' => 'A user revoked a trusted device.',
            'active' => true,
            'contains_personal_info' => true,
        ],
    );
    (new NotificationTypeSeeder)->run();
});

function makeDevTrustChallengeUser(): User
{
    return User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);
}

function attachEmail(User $user, string $email, bool $verified = false): Contact
{
    return Contact::create([
        'contact' => $email,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => $verified ? now() : null,
    ]);
}

function captureOtpSender(): FakeOtpSender
{
    $captured = new FakeOtpSender;
    app()->bind(OtpSender::class, fn (): FakeOtpSender => $captured);

    return $captured;
}

it('completes mobile sign-in with OTP and limits the bearer token to its trusted device', function (): void {
    $user = makeDevTrustChallengeUser();
    DonorAccount::factory()->create(['user_id' => $user->id]);
    attachEmail($user, 'donor@example.com', verified: true);
    $captured = captureOtpSender();
    $deviceId = '65ca3c96-caf0-4518-a985-78bc405b696a';

    $challenge = $this->postJson('/api/v1/auth/login', [
        'email' => 'donor@example.com',
        'password' => 'password',
        'device_id' => $deviceId,
    ])->assertOk()
        ->assertJsonPath('challenge_required', true)
        ->assertJsonMissingPath('access_token');

    expect($captured->sent)->toHaveCount(1);

    $tokenResponse = $this->postJson('/api/v1/auth/verify', [
        'temp_token' => $challenge->json('temp_token'),
        'code' => $captured->sent[0]['code'],
        'device_id' => $deviceId,
    ])->assertOk()
        ->assertJsonPath('user.email', 'donor@example.com');

    $token = $tokenResponse->json('access_token');
    expect($token)->toBeString()->not->toBeEmpty();

    $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Device-Id' => $deviceId,
    ])->getJson('/api/v1/auth/me')->assertOk();

    $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Device-Id' => 'abec4b96-2760-44e7-8cc6-63c60a5aed1d',
    ])->getJson('/api/v1/auth/me')->assertUnauthorized()
        ->assertJsonPath('code', 'device_not_trusted');
});

it('issues a token without another challenge for an already trusted verified device', function (): void {
    $user = makeDevTrustChallengeUser();
    DonorAccount::factory()->create(['user_id' => $user->id]);
    $contact = attachEmail($user, 'donor@example.com', verified: true);
    $deviceId = '65ca3c96-caf0-4518-a985-78bc405b696a';
    app(DeviceTrustService::class)->trust($user, $deviceId, 'ANDROID', 'Aima mobile');

    $this->postJson('/api/v1/auth/login', [
        'email' => $contact->contact,
        'password' => 'password',
        'device_id' => $deviceId,
    ])->assertOk()
        ->assertJsonMissingPath('challenge_required')
        ->assertJsonStructure(['access_token', 'token_type', 'user']);
});

it('resumes a live mobile challenge without sending another code', function (): void {
    $user = makeDevTrustChallengeUser();
    DonorAccount::factory()->create(['user_id' => $user->id]);
    attachEmail($user, 'donor@example.com', verified: true);
    $captured = captureOtpSender();
    $deviceId = '65ca3c96-caf0-4518-a985-78bc405b696a';

    $first = $this->postJson('/api/v1/auth/login', [
        'email' => 'donor@example.com',
        'password' => 'password',
        'device_id' => $deviceId,
    ])->assertOk();

    $resumed = $this->postJson('/api/v1/auth/login', [
        'email' => 'donor@example.com',
        'password' => 'password',
        'device_id' => $deviceId,
    ])->assertOk()
        ->assertJsonPath('challenge_required', true);

    expect($captured->sent)->toHaveCount(1)
        ->and($resumed->json('temp_token'))->toBeString()
        ->not->toBe($first->json('temp_token'));
});

// --- R1.7 challenge decision ---

it('does not require a challenge when the contact is verified and the device is trusted', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    app(DeviceTrustService::class)->trust($user, 'device-1', 'WEB', 'Chrome on Windows');

    expect(app(LoginChallengeService::class)->challengeRequired($user, 'device-1', $contact))->toBeFalse();
});

it('requires a challenge when the device is not trusted', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);

    expect(app(LoginChallengeService::class)->challengeRequired($user, 'unknown-device', $contact))->toBeTrue();
});

it('requires a challenge when the login contact is unverified even on a trusted device', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com');
    app(DeviceTrustService::class)->trust($user, 'device-1', 'WEB', 'Chrome on Windows');

    expect(app(LoginChallengeService::class)->challengeRequired($user, 'device-1', $contact))->toBeTrue();
});

it('evaluates the formula without consulting login_otp_challenges', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    app(DeviceTrustService::class)->trust($user, 'device-1', 'WEB', 'Chrome on Windows');

    LoginOtpChallenge::create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'device_id' => 'device-1',
        'otp' => Hash::make('123456'),
        'otp_expiry' => now()->addMinutes(5),
        'resend_count' => 0,
        'failed_attempts' => 0,
    ]);

    expect(app(LoginChallengeService::class)->challengeRequired($user, 'device-1', $contact))->toBeFalse();
});

// --- DeviceTrustService ---

it('treats a missing device id as untrusted without looking up the database', function (): void {
    $user = makeDevTrustChallengeUser();

    expect(app(DeviceTrustService::class)->isTrusted($user, null))->toBeFalse()
        ->and(UserTrustedDevice::count())->toBe(0);
});

it('reports a trusted device as trusted and an unknown device as untrusted', function (): void {
    $user = makeDevTrustChallengeUser();
    $devices = app(DeviceTrustService::class);

    $devices->trust($user, 'device-1', 'WEB', 'Chrome on Windows');

    expect($devices->isTrusted($user, 'device-1'))->toBeTrue()
        ->and($devices->isTrusted($user, 'device-2'))->toBeFalse();
});

it('audits DEVICE_TRUSTED once per device and refreshes on later logins (R1.6)', function (): void {
    $user = makeDevTrustChallengeUser();
    $devices = app(DeviceTrustService::class);

    $devices->trust($user, 'device-1', 'WEB', 'Chrome on Windows');
    $devices->trust($user, 'device-1', 'WEB', 'Chrome on Windows');

    expect(Audit::where('action_id', AuditActionType::where('code', 'DEVICE_TRUSTED')->value('id'))->count())->toBe(1)
        ->and(UserTrustedDevice::where('device_id', 'device-1')->count())->toBe(1);
});

it('notifies the person of a newly trusted device only when they already trust another (R1.6)', function (): void {
    $user = makeDevTrustChallengeUser();
    $devices = app(DeviceTrustService::class);

    // The first device is the one they are signing in on: nothing to warn them about.
    $devices->trust($user, 'device-1', 'WEB', 'Chrome on Windows');

    expect(Notification::query()->count())->toBe(0);

    $devices->trust($user, 'device-2', 'WEB', 'Safari on macOS');

    $notification = Notification::query()->sole();

    expect($notification->type()->is(NotificationType::where('code', 'DEVICE_TRUSTED')->first()))->toBeTrue()
        ->and($notification->notification)->toMatchArray([
            'device_id' => 'device-2',
            'platform' => 'WEB',
            'label' => 'Safari on macOS',
        ])
        ->and(NotificationAudience::query()->where('notification_id', $notification->id)->value('role'))->toBe(AccountRole::All)
        ->and(NotificationAudience::query()->where('user_id', $user->id)->count())->toBe(1);
    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id
            && $job->userId === $user->id
            && $job->afterCommit,
    );
});

it('derives platform and label from the request user-agent when omitted', function (): void {
    request()->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36');
    $user = makeDevTrustChallengeUser();

    app(DeviceTrustService::class)->trust($user, 'device-1');

    $device = UserTrustedDevice::where('device_id', 'device-1')->first();
    expect($device->platform)->toBe('WEB')
        ->and($device->label)->toBe('Chrome on Windows');
});

// --- LoginChallengeService::issue ---

it('issues a code for a new triple, storing a hash and delivering the plaintext', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $captured = captureOtpSender();

    $code = app(LoginChallengeService::class)->issue($user, $contact, 'device-1');

    $challenge = LoginOtpChallenge::where('device_id', 'device-1')->first();

    expect($code)->toMatch('/^\d{6}$/')
        ->and($challenge->otp)->not->toBe($code)
        ->and(Hash::check($code, $challenge->otp))->toBeTrue()
        ->and($challenge->resend_count)->toBe(0)
        ->and($challenge->failed_attempts)->toBe(0)
        ->and($challenge->resolved_at)->toBeNull()
        ->and($challenge->otp_expiry)->toBeInstanceOf(DateTimeInterface::class)
        ->and($captured->sent)->toHaveCount(1)
        ->and($captured->sent[0]['code'])->toBe($code);
});

it('blocks re-issue while the previous code is still live', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);

    $service->issue($user, $contact, 'device-1');

    expect(fn () => $service->issue($user, $contact, 'device-1'))
        ->toThrow(ValidationException::class);
});

it('carries on to the live code instead of sending another when the person signs in again (R1.6)', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $captured = captureOtpSender();
    $service = app(LoginChallengeService::class);

    $service->resolveChallenge($user, $contact, 'device-1');

    expect($service->resolveChallenge($user, $contact, 'device-1'))->toBeTrue()
        ->and($captured->sent)->toHaveCount(1)
        ->and(LoginOtpChallenge::count())->toBe(1);
});

it('updates the same row on re-issue after expiry', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);

    $first = $service->issue($user, $contact, 'device-1');
    LoginOtpChallenge::first()->forceFill(['otp_expiry' => now()->subMinute()])->save();

    $second = $service->issue($user, $contact, 'device-1');

    expect(LoginOtpChallenge::count())->toBe(1)
        ->and($first)->not->toBe($second)
        ->and(LoginOtpChallenge::first()->resend_count)->toBe(1)
        ->and(LoginOtpChallenge::first()->failed_attempts)->toBe(0);
});

it('allows only one unresolved challenge per user/contact/device triple', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);

    LoginOtpChallenge::create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'device_id' => 'device-1',
        'otp' => Hash::make('123456'),
        'otp_expiry' => now()->addMinutes(5),
        'resend_count' => 0,
        'failed_attempts' => 0,
    ]);

    expect(fn () => LoginOtpChallenge::create([
        'user_id' => $user->id,
        'contact_id' => $contact->id,
        'device_id' => 'device-1',
        'otp' => Hash::make('654321'),
        'otp_expiry' => now()->addMinutes(5),
        'resend_count' => 0,
        'failed_attempts' => 0,
    ]))->toThrow(QueryException::class);
});

// --- LoginChallengeService::verify ---

it('fails a mismatched code and counts the attempt', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);
    $service->issue($user, $contact, 'device-1');

    expect($service->verify($user, $contact, 'device-1', '000000'))->toBeFalse()
        ->and(LoginOtpChallenge::first()->failed_attempts)->toBe(1);
});

it('locks the challenge after reaching the max failed attempts', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);
    $service->issue($user, $contact, 'device-1');

    foreach (range(1, 4) as $_) {
        $service->verify($user, $contact, 'device-1', '000000');
    }

    // A lockout retires the challenge by resolving it, since `otp`/`otp_expiry`
    // are NOT NULL and cannot be cleared in place. The row is retained, not
    // deleted, and no longer counts as the active challenge for the triple.
    expect(fn () => $service->verify($user, $contact, 'device-1', '000000'))
        ->toThrow(ValidationException::class)
        ->and(LoginOtpChallenge::first()->resolved_at)->not->toBeNull()
        ->and(LoginOtpChallenge::first()->failed_attempts)->toBe(0);

    // And the triple can be challenged again, since a resolved row no longer
    // trips the partial unique index.
    expect($service->issue($user, $contact, 'device-1'))->toHaveLength(6);
});

it('rejects an expired code', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    LoginOtpChallenge::first()->forceFill(['otp_expiry' => now()->subMinute()])->save();

    expect(fn () => $service->verify($user, $contact, 'device-1', $code))
        ->toThrow(ValidationException::class);
});

it('throws when no unresolved challenge exists for the triple', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);

    expect(fn () => $service->verify($user, $contact, 'device-1', '123456'))
        ->toThrow(ValidationException::class);
});

it('resolves the challenge and trusts the device on a correct code', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    expect($service->verify($user, $contact, 'device-1', $code))->toBeTrue()
        ->and(LoginOtpChallenge::first()->resolved_at)->not->toBeNull()
        ->and(LoginOtpChallenge::count())->toBe(1)
        ->and(app(DeviceTrustService::class)->isTrusted($user, 'device-1'))->toBeTrue()
        ->and(Audit::where('action_id', AuditActionType::where('code', 'DEVICE_TRUSTED')->value('id'))->count())->toBe(1);
});

it('verifies the unverified contact while the device is already trusted', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: false);
    $devices = app(DeviceTrustService::class);
    $devices->trust($user, 'device-1', 'WEB', 'Chrome on Windows');
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    expect($service->verify($user, $contact, 'device-1', $code))->toBeTrue()
        ->and($contact->fresh()->verified_at)->not->toBeNull()
        ->and(Audit::where('action_id', AuditActionType::where('code', 'DEVICE_TRUSTED')->value('id'))->count())->toBe(1);
});

it('verifies the contact and trusts the device in the same success step', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: false);
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    expect($service->verify($user, $contact, 'device-1', $code))->toBeTrue()
        ->and($contact->fresh()->verified_at)->not->toBeNull()
        ->and(app(DeviceTrustService::class)->isTrusted($user, 'device-1'))->toBeTrue()
        ->and(LoginOtpChallenge::first()->resolved_at)->not->toBeNull();
});

it('rolls the whole success step back if device trust fails', function (): void {
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: false);
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    AuditActionType::where('code', 'DEVICE_TRUSTED')->delete();

    expect(fn () => $service->verify($user, $contact, 'device-1', $code))
        ->toThrow(RuntimeException::class)
        ->and($contact->fresh()->verified_at)->toBeNull()
        ->and(LoginOtpChallenge::first()->resolved_at)->toBeNull()
        ->and(UserTrustedDevice::where('device_id', 'device-1')->count())->toBe(0)
        ->and(Cache::has('device-trust:'.$user->id.':device-1'))->toBeFalse();
});

it('audits CONTACT_VERIFIED when the code verifies the contact', function (): void {
    // R1.3: the code is what proves ownership, so resolving the challenge is
    // what verifies the contact and the two belong in one transaction.
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: false);
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    $service->verify($user, $contact, 'device-1', $code);

    $audit = Audit::where('action_id', AuditActionType::where('code', 'CONTACT_VERIFIED')->value('id'))->first();

    expect($audit)->not->toBeNull()
        ->and($audit->subject_type)->toBe('users')
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->actor_id)->toBe($user->id)
        ->and($audit->details['contact_id'])->toBe($contact->id)
        ->and($audit->details['kind'])->toBe('EMAIL');
});

it('writes no CONTACT_VERIFIED when the challenge only had to trust a device', function (): void {
    // The same method resolves a challenge for an already-verified contact, where
    // nothing was verified. An audit written unconditionally would claim a
    // verification that never happened, so the guard matters.
    $user = makeDevTrustChallengeUser();
    $contact = attachEmail($user, 'staff@example.com', verified: true);
    $service = app(LoginChallengeService::class);
    $code = $service->issue($user, $contact, 'device-1');

    $service->verify($user, $contact, 'device-1', $code);

    expect(app(DeviceTrustService::class)->isTrusted($user, 'device-1'))->toBeTrue()
        ->and(Audit::where('action_id', AuditActionType::where('code', 'CONTACT_VERIFIED')->value('id'))->count())->toBe(0);
});
