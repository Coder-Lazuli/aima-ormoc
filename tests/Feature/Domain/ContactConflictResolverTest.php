<?php

use App\Actions\ContactConflictResolver;
use App\Enums\ContactConflictMethod;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\Profile;
use App\Models\User;
use App\Services\Otp\ContactOtpService;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Validation\ValidationException;

final class RecordingOtpSender implements OtpSender
{
    /**
     * @var array<int, array{target: Contact, code: string}>
     */
    public array $sent = [];

    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        $this->sent[] = ['target' => $target, 'code' => $code];
    }
}

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();

    $this->sender = new RecordingOtpSender;
    app()->instance(OtpSender::class, $this->sender);
});
function resolverUser(string $firstName = 'Juan', string $lastName = 'Dela Cruz'): User
{
    $profile = Profile::factory()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
        'sex' => 'MALE',
    ]);

    return User::factory()->create([
        'profile_id' => $profile->id,
        'password' => 'password',
        'status' => 'UNVERIFIED',
    ]);
}

function resolverContact(User $claimant, string $value, int $hoursOld, string $kind = 'EMAIL'): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => $kind,
        'claiming_user_id' => $claimant->id,
        'user_claimed_at' => now()->subHours($hoursOld),
        'created_at' => now()->subHours($hoursOld),
    ]);
}

it('offers a staleness override for a stale claim and a one-time code for a fresh one (R1.4)', function (): void {
    $claimant = resolverUser();
    $stale = resolverContact($claimant, 'stale@example.com', 25);
    $fresh = resolverContact($claimant, 'fresh@example.com', 1, 'PHONE_NUMBER');

    $resolver = app(ContactConflictResolver::class);

    expect($resolver->availableMethods($stale))->toBe([ContactConflictMethod::Stale])
        ->and($resolver->availableMethods($fresh))->toBe([ContactConflictMethod::Otp])
        ->and($resolver->isStale($stale))->toBeTrue()
        ->and($resolver->isStale($fresh))->toBeFalse();
});

it('resolves a stale claim directly and audits CONTACT_OVERRIDE_STALE (R1.4)', function (): void {
    $claimant = resolverUser('Old', 'Claimant');
    $contact = resolverContact($claimant, 'stale@example.com', 25);
    $actor = resolverUser('Acting', 'Staff');

    app(ContactConflictResolver::class)->overrideStale($contact, $actor, 'BLOOD_BANK_ADMINISTRATOR');

    $fresh = $contact->fresh();

    expect($fresh->claiming_user_id)->toBeNull()
        ->and($fresh->user_claimed_at)->toBeNull()
        ->and($fresh->verified_at)->toBeNull()
        ->and($this->sender->sent)->toBeEmpty();

    $audit = Audit::query()
        ->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_STALE'))
        ->firstOrFail();

    expect($audit->subject_id)->toBe($claimant->id)
        ->and($audit->actor_id)->toBe($actor->id)
        ->and($audit->details)->toEqualCanonicalizing(['contact_id' => $contact->id, 'method' => 'stale']);
});

it('refuses a staleness override on a fresh claim (R1.4)', function (): void {
    $contact = resolverContact(resolverUser(), 'fresh@example.com', 1);
    $actor = resolverUser();

    expect(fn () => app(ContactConflictResolver::class)->overrideStale($contact, $actor))
        ->toThrow(ValidationException::class, 'still fresh');
});

it('sends the one-time code to the contested contact itself, not to the current claimant (R1.4)', function (): void {
    $claimant = resolverUser('Old', 'Claimant');
    $contested = resolverContact($claimant, 'contested@example.com', 1);
    // A second, verified contact of the claimant must not receive anything.
    $other = Contact::create([
        'contact' => 'other@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $claimant->id,
        'user_claimed_at' => now()->subHours(2),
        'verified_at' => now()->subHour(),
        'created_at' => now()->subHours(2),
    ]);

    app(ContactConflictResolver::class)->issueOtp($contested);

    expect($this->sender->sent)->toHaveCount(1)
        ->and($this->sender->sent[0]['target']->is($contested))->toBeTrue()
        ->and($this->sender->sent[0]['target']->is($other))->toBeFalse();
});

it('sends the code even when the claimant has no other verified contact (R1.4)', function (): void {
    $contested = resolverContact(resolverUser(), 'contested@example.com', 1);

    app(ContactConflictResolver::class)->issueOtp($contested);

    expect($this->sender->sent)->toHaveCount(1);
});

it('lets whoever enters the code correctly supersede the prior claim and audits CONTACT_OVERRIDE_OTP (R1.4)', function (): void {
    $claimant = resolverUser('Old', 'Claimant');
    $contested = resolverContact($claimant, 'contested@example.com', 1);
    $actor = resolverUser('Acting', 'Staff');

    $resolver = app(ContactConflictResolver::class);
    $resolver->issueOtp($contested);
    $code = $this->sender->sent[0]['code'];

    expect($resolver->verifyOtp($contested->fresh(), $code, $actor))->toBeInstanceOf(Contact::class)
        ->and($contested->fresh()->claiming_user_id)->toBeNull();

    $audit = Audit::query()
        ->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))
        ->firstOrFail();

    expect($audit->subject_id)->toBe($claimant->id)
        ->and($audit->actor_id)->toBe($actor->id)
        ->and($audit->details)->toEqualCanonicalizing(['contact_id' => $contested->id, 'method' => 'otp']);
});

it('rejects a wrong code without releasing the claim (R1.4)', function (): void {
    $claimant = resolverUser();
    $contested = resolverContact($claimant, 'contested@example.com', 1);

    app(ContactConflictResolver::class)->issueOtp($contested);

    expect(fn () => app(ContactConflictResolver::class)->verifyOtp($contested->fresh(), '000000'))
        ->toThrow(ValidationException::class, 'incorrect')
        ->and($contested->fresh()->claiming_user_id)->toBe($claimant->id);

    expect(Audit::query()
        ->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))
        ->count())->toBe(0);
});

it('applies the standard OTP resend cooldown to the conflict code (R1.3, R1.4)', function (): void {
    $contested = resolverContact(resolverUser(), 'contested@example.com', 1);
    $resolver = app(ContactConflictResolver::class);

    $resolver->issueOtp($contested);

    expect(fn () => $resolver->issueOtp($contested->fresh()))
        ->toThrow(ValidationException::class, 'already sent')
        ->and($this->sender->sent)->toHaveCount(1);
});

it('rejects sending a code for a stale claim (R1.4)', function (): void {
    $contested = resolverContact(resolverUser(), 'contested@example.com', 25);

    expect(fn () => app(ContactConflictResolver::class)->issueOtp($contested))
        ->toThrow(ValidationException::class, 'stale')
        ->and($this->sender->sent)->toBeEmpty();
});

it('rejects entering a code for a stale claim (R1.4)', function (): void {
    $contested = resolverContact(resolverUser(), 'contested@example.com', 25);

    expect(fn () => app(ContactConflictResolver::class)->verifyOtp($contested, '123456'))
        ->toThrow(ValidationException::class, 'stale');
});

it('rejects resolution when the contact has no unsettled claim (R1.4)', function (): void {
    $contact = Contact::create(['contact' => 'free@example.com', 'kind' => 'EMAIL']);

    expect(fn () => app(ContactConflictResolver::class)->overrideStale($contact))
        ->toThrow(ValidationException::class, 'no unsettled claim');
});

it('sends a staff conflict code even when the shared per-contact allowance is used up (R1.4)', function (): void {
    $contested = resolverContact(resolverUser(), 'busy@example.com', 1);
    $staff = resolverUser('Acting', 'Staff');

    // Someone else (the claimant's own resends, the public password reset) has used the shared allowance.
    $service = app(ContactOtpService::class);
    foreach (range(1, ContactOtpService::MAX_ISSUES_PER_HOUR) as $_) {
        $service->issue($contested->fresh());
        Contact::query()->whereKey($contested->id)->update(['claim_otp_expiry' => null]);
    }

    expect(fn () => $service->issue($contested->fresh()))->toThrow(ValidationException::class, 'Too many codes');

    app(ContactConflictResolver::class)->issueOtp($contested->fresh(), $staff);

    expect($this->sender->sent)->toHaveCount(1);
});

it('checks a code without releasing the claim, then releases it on proof (R1.4)', function (): void {
    $claimant = resolverUser('Old', 'Claimant');
    $contested = resolverContact($claimant, 'proof@example.com', 1);
    $actor = resolverUser('Acting', 'Staff');
    $resolver = app(ContactConflictResolver::class);

    $resolver->issueOtp($contested);
    $resolver->checkOtp($contested->fresh(), $this->sender->sent[0]['code']);

    expect($contested->fresh()->claiming_user_id)->toBe($claimant->id)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))->count())->toBe(0);

    $resolver->overrideProven($contested->fresh(), $actor);

    expect($contested->fresh()->claiming_user_id)->toBeNull();

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))->firstOrFail();

    expect($audit->subject_id)->toBe($claimant->id)
        ->and($audit->actor_id)->toBe($actor->id);
});

it('rejects a wrong code when checking, without releasing the claim (R1.4)', function (): void {
    $claimant = resolverUser();
    $contested = resolverContact($claimant, 'proof2@example.com', 1);
    $resolver = app(ContactConflictResolver::class);

    $resolver->issueOtp($contested);

    expect(fn () => $resolver->checkOtp($contested->fresh(), '000000'))->toThrow(ValidationException::class, 'incorrect')
        ->and($contested->fresh()->claiming_user_id)->toBe($claimant->id);
});
