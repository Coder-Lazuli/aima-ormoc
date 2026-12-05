<?php

use App\Actions\AddOwnContactAction;
use App\Enums\ProfileBlockStatus;
use App\Exceptions\CodeNotSent;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * R1.23 (drafted, B113) — a donor adds a contact, or verifies one of their own, with a code sent to it. The contact
 * is claimed only once the code is entered, so there is never a half-added one; what is said about a contact that
 * belongs to someone else is the same whatever its state.
 */

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->codes = new class implements OtpSender
    {
        public ?string $code = null;

        public ?string $sentTo = null;

        public int $sent = 0;

        public ?Throwable $fails = null;

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            if ($this->fails !== null) {
                throw $this->fails;
            }

            $this->code = $code;
            $this->sentTo = $target->contact;
            $this->sent++;
        }
    };
    app()->instance(OtpSender::class, $this->codes);

    $this->user = ownUser();
    ownContact($this->user, 'me@example.com');
});

function ownUser(): User
{
    return User::factory()->create(['status' => 'UNVERIFIED']);
}

function ownContact(User $user, string $value, bool $verified = true, ?DateTimeInterface $claimedAt = null): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => str_contains($value, '@') ? 'EMAIL' : 'PHONE_NUMBER',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => $claimedAt ?? now(),
        'verified_at' => $verified ? now() : null,
        'created_at' => now(),
    ]);
}

function ownAction(): AddOwnContactAction
{
    return app(AddOwnContactAction::class);
}

function ownAudits(string $code): int
{
    return Audit::query()->whereHas('action', fn ($query) => $query->where('code', $code))->count();
}

it('claims a free contact as verified only once the code sent to it is entered, and audits and announces it (R1.23)', function (): void {
    ownAction()->sendCode($this->user, 'new@example.com', 'password');

    expect($this->codes->sentTo)->toBe('new@example.com')
        ->and(Contact::byValue('new@example.com')->exists())->toBeFalse();

    $contact = ownAction()->confirm($this->user, $this->codes->code);

    expect($contact->claiming_user_id)->toBe($this->user->id)
        ->and($contact->verified_at)->not->toBeNull()
        ->and($contact->claim_otp)->toBeNull();

    $verified = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_VERIFIED'))->firstOrFail();

    expect(ownAudits('CONTACT_CLAIMED'))->toBe(1)
        ->and($verified->actor_id)->toBe($this->user->id)
        ->and($verified->details['contact_id'])->toBe($contact->id);

    // The person's other contacts hear of it, so a stolen session cannot add one quietly.
    $notice = Notification::query()->firstOrFail();

    expect($notice->type()->is(NotificationType::where('code', 'CONTACT_ADDED')->first()))->toBeTrue()
        ->and($notice->notification)->toMatchArray(['contact_id' => $contact->id, 'kind' => 'EMAIL']);
});

it('sends nothing without the current password, and counts the wrong guesses (R1.23)', function (): void {
    expect(fn () => ownAction()->sendCode($this->user, 'new@example.com', 'not-the-password'))
        ->toThrow(ValidationException::class);

    expect($this->codes->sent)->toBe(0)
        ->and(fn () => ownAction()->confirm($this->user, '123456'))
        ->toThrow(ValidationException::class, 'Send a code to the contact first.');
});

it('spends the code on the fifth wrong guess, and the right one then no longer works (R1.3, R1.23)', function (): void {
    ownAction()->sendCode($this->user, 'new@example.com', 'password');
    $right = $this->codes->code;
    $wrong = $right === '111111' ? '222222' : '111111';

    foreach (range(1, 4) as $guess) {
        expect(fn () => ownAction()->confirm($this->user, $wrong))->toThrow(ValidationException::class, 'The code is incorrect.');
    }

    expect(fn () => ownAction()->confirm($this->user, $wrong))->toThrow(ValidationException::class, 'Too many incorrect attempts');
    expect(fn () => ownAction()->confirm($this->user, $right))->toThrow(ValidationException::class, 'Send a code to the contact first.');
    expect(Contact::byValue('new@example.com')->exists())->toBeFalse();
});

it('refuses an expired code (R1.3, R1.23)', function (): void {
    ownAction()->sendCode($this->user, 'new@example.com', 'password');

    $this->travel(AddOwnContactAction::TTL_MINUTES + 1)->minutes();

    expect(fn () => ownAction()->confirm($this->user, $this->codes->code))->toThrow(ValidationException::class);
    expect(Contact::byValue('new@example.com')->exists())->toBeFalse();
});

it('asks for a new code only after the live one has expired (R1.3, R1.23)', function (): void {
    ownAction()->sendCode($this->user, 'new@example.com', 'password');

    expect(fn () => ownAction()->sendCode($this->user, 'new@example.com', 'password'))
        ->toThrow(ValidationException::class, 'A code was already sent');

    expect($this->codes->sent)->toBe(1);
});

it('says the same about a contact verified to someone else as about a free one, and sends nothing to it (R1.2, R7.x privacy)', function (): void {
    $other = ownUser();
    $held = ownContact($other, 'held@example.com');

    $free = ownAction()->sendCode($this->user, 'free@example.com', 'password');
    $blocked = ownAction()->sendCode($this->user, 'held@example.com', 'password');

    expect(array_keys($blocked))->toBe(array_keys($free))
        ->and($this->codes->sent)->toBe(1)
        ->and($this->codes->sentTo)->toBe('free@example.com');

    // Whatever is typed, it fails as a wrong code does, and the contact stays with its holder.
    foreach (range(1, 4) as $guess) {
        expect(fn () => ownAction()->confirm($this->user, '123456'))->toThrow(ValidationException::class, 'The code is incorrect.');
    }

    expect(fn () => ownAction()->confirm($this->user, '123456'))->toThrow(ValidationException::class, 'Too many incorrect attempts');
    expect($held->fresh()->claiming_user_id)->toBe($other->id);
});

it('lets the code settle a fresh unverified claim by another account, as registration does (R1.4, R1.23)', function (): void {
    $other = ownUser();
    $contested = ownContact($other, 'contested@example.com', verified: false);

    ownAction()->sendCode($this->user, 'contested@example.com', 'password');

    expect($this->codes->sentTo)->toBe('contested@example.com');

    $contact = ownAction()->confirm($this->user, $this->codes->code);

    expect($contact->is($contested))->toBeTrue()
        ->and($contact->claiming_user_id)->toBe($this->user->id)
        ->and($contact->verified_at)->not->toBeNull()
        ->and(ownAudits('CONTACT_OVERRIDE_OTP'))->toBe(1);
});

it('still asks for the code when the other claim is stale, then replaces it (R1.4, R1.23)', function (): void {
    $other = ownUser();
    ownContact($other, 'old@example.com', verified: false, claimedAt: now()->subHours(30));

    ownAction()->sendCode($this->user, 'old@example.com', 'password');

    expect($this->codes->sentTo)->toBe('old@example.com');

    $contact = ownAction()->confirm($this->user, $this->codes->code);

    expect($contact->claiming_user_id)->toBe($this->user->id)
        ->and($contact->verified_at)->not->toBeNull();
});

it('refuses a contact the person already holds, and one an app admin revoked from them (R1.12, R1.20, R1.23)', function (): void {
    $revoked = Contact::create(['contact' => 'revoked@example.com', 'kind' => 'EMAIL', 'created_at' => now()]);
    app(AuditService::class)->record(
        code: 'CONTACT_RELEASED',
        subjectType: 'users',
        subjectId: $this->user->id,
        description: 'Revoked',
        details: ['contact_id' => $revoked->id, 'reason' => 'dispute'],
        actor: ownUser(),
    );

    expect(fn () => ownAction()->sendCode($this->user, 'me@example.com', 'password'))
        ->toThrow(ValidationException::class, 'already one of your contacts');
    expect(fn () => ownAction()->sendCode($this->user, 'revoked@example.com', 'password'))
        ->toThrow(ValidationException::class, 'Only an app admin can add it back');

    expect($this->codes->sent)->toBe(0);
});

it('holds a person to two email addresses and two mobile numbers, so one can be swapped for another (R1.23)', function (): void {
    ownContact($this->user, 'second@example.com');
    ownContact($this->user, '+639171112222');

    expect(fn () => ownAction()->sendCode($this->user, 'third@example.com', 'password'))
        ->toThrow(ValidationException::class, 'two email addresses');

    ownAction()->sendCode($this->user, '0917 333 4444', 'password');
    $phone = ownAction()->confirm($this->user, $this->codes->code);

    expect($phone->contact)->toBe('+639173334444')
        ->and($this->user->contacts()->count())->toBe(4);

    ownContact(ownUser(), '+639175550000');

    expect(fn () => ownAction()->sendCode($this->user, '0917 555 6666', 'password'))
        ->toThrow(ValidationException::class, 'two mobile numbers');
});

it('lets a person ask for only five codes an hour, whatever the contact (R1.3, R1.23)', function (): void {
    foreach (range(1, AddOwnContactAction::MAX_CODES_PER_USER_PER_HOUR) as $number) {
        ownAction()->sendCode($this->user, "try{$number}@example.com", 'password');
        $this->travel(AddOwnContactAction::TTL_MINUTES + 1)->minutes();
    }

    expect(fn () => ownAction()->sendCode($this->user, 'one-more@example.com', 'password'))
        ->toThrow(ValidationException::class, 'Too many codes');
});

it('verifies one of the person\'s own unverified contacts with a code, without a second claim or notice (R1.22, R1.23)', function (): void {
    $own = ownContact($this->user, 'pending@example.com', verified: false);

    ownAction()->sendCode($this->user, 'pending@example.com', 'password');
    $contact = ownAction()->confirm($this->user, $this->codes->code);

    expect($contact->is($own))->toBeTrue()
        ->and($contact->verified_at)->not->toBeNull()
        ->and(ownAudits('CONTACT_VERIFIED'))->toBe(1)
        ->and(ownAudits('CONTACT_CLAIMED'))->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('leaves nothing behind when the code could not be delivered (R1.3, R1.23)', function (): void {
    $this->codes->fails = new RuntimeException('mail server down');

    expect(fn () => ownAction()->sendCode($this->user, 'new@example.com', 'password'))->toThrow(CodeNotSent::class);

    $this->codes->fails = null;

    expect(fn () => ownAction()->confirm($this->user, '123456'))->toThrow(ValidationException::class, 'Send a code to the contact first.');

    // The person can try again at once.
    ownAction()->sendCode($this->user, 'new@example.com', 'password');
    expect($this->codes->sent)->toBe(1);
});

it('does not change the contacts of a blocked profile (R2.2, R1.23)', function (): void {
    $profile = Profile::query()->findOrFail($this->user->profile_id);
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked])->saveQuietly();

    expect(fn () => ownAction()->sendCode($this->user->refresh(), 'new@example.com', 'password'))
        ->toThrow(AuthorizationException::class);
});

it('does not take a code meant for another person\'s add (R1.23)', function (): void {
    ownAction()->sendCode($this->user, 'new@example.com', 'password');
    $someone = ownUser();

    expect(fn () => ownAction()->confirm($someone, $this->codes->code))->toThrow(ValidationException::class, 'Send a code to the contact first.');
});
