<?php

use App\Actions\AddOwnContactAction;
use App\Enums\ProfileBlockStatus;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
 * R1.23 (drafted, B113) — the donor API adds and verifies a contact through the same action as the donor panel: a
 * code is sent to the contact (with the current password), and the contact is claimed only when it is entered.
 */

const ADD_CONTACT_DEVICE = 'a1b2c3d4-5e6f-4a7b-8c9d-0e1f2a3b4c5d';

beforeEach(function (): void {
    Cache::flush();
    Queue::fake([DeliverNotificationContact::class]);
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->codes = new class implements OtpSender
    {
        public ?string $code = null;

        public ?string $sentTo = null;

        public int $sent = 0;

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            $this->code = $code;
            $this->sentTo = $target->contact;
            $this->sent++;
        }
    };
    app()->instance(OtpSender::class, $this->codes);

    [$this->user, $this->headers] = addContactApiDonor();
});

/**
 * A signed-in donor with one verified email.
 *
 * @return array{0: User, 1: array<string, string>}
 */
function addContactApiDonor(string $email = 'me@example.test'): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'created_at' => now(), 'verified_at' => now()]);

    app(DeviceTrustService::class)->trust($user, ADD_CONTACT_DEVICE, 'ANDROID', 'Phone');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => ADD_CONTACT_DEVICE])->save();

    return [$user, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => ADD_CONTACT_DEVICE]];
}

function addContactSend(object $test, string $contact, string $password = 'password')
{
    return $test->withHeaders($test->headers)->postJson('/api/v1/donor/contacts/code', ['contact' => $contact, 'password' => $password]);
}

function addContactConfirm(object $test, string $code)
{
    return $test->withHeaders($test->headers)->postJson('/api/v1/donor/contacts', ['code' => $code]);
}

it('needs a signed-in donor to ask for a code or to add a contact (R1.23)', function (): void {
    $this->postJson('/api/v1/donor/contacts/code', ['contact' => 'new@example.test', 'password' => 'password'])->assertUnauthorized();
    $this->postJson('/api/v1/donor/contacts', ['code' => '123456'])->assertUnauthorized();
});

it('sends a code to the contact and claims nothing until it is entered, then adds it verified (R1.23)', function (): void {
    addContactSend($this, 'new@example.test')
        ->assertOk()
        ->assertJsonPath('data.contact', 'new@example.test')
        ->assertJsonStructure(['data' => ['contact', 'expires_at']]);

    expect($this->codes->sentTo)->toBe('new@example.test')
        ->and(Contact::byValue('new@example.test')->exists())->toBeFalse();

    addContactConfirm($this, $this->codes->code)
        ->assertCreated()
        ->assertJsonPath('data.contact', 'new@example.test')
        ->assertJsonPath('data.kind', 'EMAIL')
        ->assertJsonPath('data.verified', true)
        ->assertJsonPath('data.can_remove', true);

    // It is the donor's now, listed with their others, and the donor's contacts are told.
    $this->withHeaders($this->headers)->getJson('/api/v1/donor/contacts')->assertOk()->assertJsonCount(2, 'data');

    expect(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_VERIFIED'))->where('subject_id', $this->user->id)->count())->toBe(1)
        ->and(Notification::query()->count())->toBe(1);
});

it('never puts the code or its hash in what it returns (R1.23)', function (): void {
    $sent = addContactSend($this, 'new@example.test')->assertOk()->getContent();

    expect($sent)->not->toContain($this->codes->code)->not->toContain('hash')->not->toContain('attempts');
});

it('refuses a wrong current password and sends nothing (R1.23)', function (): void {
    addContactSend($this, 'new@example.test', 'not-it')->assertStatus(422)->assertJsonValidationErrors('password');

    expect($this->codes->sent)->toBe(0);
});

it('reports a wrong code on the code, and the fifth spends it (R1.3, R1.23)', function (): void {
    addContactSend($this, 'new@example.test')->assertOk();
    $wrong = $this->codes->code === '111111' ? '222222' : '111111';

    foreach (range(1, 4) as $_) {
        addContactConfirm($this, $wrong)->assertStatus(422)->assertJsonValidationErrors('code');
    }

    addContactConfirm($this, $wrong)->assertStatus(422);
    addContactConfirm($this, $this->codes->code)->assertStatus(422)->assertJsonPath('errors.code.0', 'Send a code to the contact first.');

    expect(Contact::byValue('new@example.test')->exists())->toBeFalse();
});

it('asks for a code before it takes one, and for six digits (R1.23)', function (): void {
    addContactConfirm($this, '123456')->assertStatus(422)->assertJsonValidationErrors('code');
    addContactConfirm($this, '12ab')->assertStatus(422)->assertJsonValidationErrors('code');
    $this->withHeaders($this->headers)->postJson('/api/v1/donor/contacts/code', [])->assertStatus(422)->assertJsonValidationErrors(['contact', 'password']);
    addContactSend($this, 'not a contact')->assertStatus(422)->assertJsonValidationErrors('contact');
});

it('answers a contact verified to someone else exactly as it answers a free one, and sends it nothing (R1.2, R1.23)', function (): void {
    [$other] = addContactApiDonor('held@example.test');
    $held = Contact::byValue('held@example.test')->firstOrFail();

    $free = addContactSend($this, 'free@example.test')->assertOk()->json();
    $this->travel(AddOwnContactAction::TTL_MINUTES + 1)->minutes();
    $blocked = addContactSend($this, 'held@example.test')->assertOk()->json();

    expect(array_keys($blocked['data']))->toBe(array_keys($free['data']))
        ->and($this->codes->sent)->toBe(1)
        ->and($this->codes->sentTo)->toBe('free@example.test');

    addContactConfirm($this, '123456')->assertStatus(422)->assertJsonPath('errors.code.0', 'The code is incorrect.');
    expect($held->fresh()->claiming_user_id)->toBe($other->id);
});

it('refuses a contact the donor already holds, and a third email address (R1.23)', function (): void {
    Contact::create(['contact' => 'second@example.test', 'kind' => 'EMAIL', 'claiming_user_id' => $this->user->id, 'created_at' => now(), 'verified_at' => now()]);

    addContactSend($this, 'me@example.test')->assertStatus(422)->assertJsonValidationErrors('contact');
    addContactSend($this, 'third@example.test')->assertStatus(422)->assertJsonValidationErrors('contact');

    expect($this->codes->sent)->toBe(0);
});

it('verifies one of the donor\'s own unverified contacts through the same two calls (R1.22, R1.23)', function (): void {
    $own = Contact::create(['contact' => 'pending@example.test', 'kind' => 'EMAIL', 'claiming_user_id' => $this->user->id, 'created_at' => now(), 'user_claimed_at' => now()]);

    addContactSend($this, 'pending@example.test')->assertOk();
    addContactConfirm($this, $this->codes->code)->assertCreated()->assertJsonPath('data.id', $own->id)->assertJsonPath('data.verified', true);

    expect($this->user->contacts()->count())->toBe(2);
});

it('does not change the contacts of a blocked profile (R2.2, R1.23)', function (): void {
    Profile::query()->findOrFail($this->user->profile_id)->forceFill(['block_status' => ProfileBlockStatus::Blocked])->saveQuietly();

    addContactSend($this, 'new@example.test')->assertForbidden();

    expect($this->codes->sent)->toBe(0);
});
