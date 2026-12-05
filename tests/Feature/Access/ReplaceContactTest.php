<?php

use App\Actions\ContactConflictResolver;
use App\Actions\ReleaseContactAction;
use App\Actions\ReplaceContactAction;
use App\Enums\ContactConflictMethod;
use App\Filament\Resources\Users\Accounts\AccountActions;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Models\AccountToken;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\Otp\OtpSender;
use App\Support\RevokedContacts;
use Carbon\CarbonInterface;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R1.19: replacing an unverified contact, the fix for a typo at registration.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->appAdmin = User::factory()->withAppAdmin()->create();

    $this->links = new class implements AccountLinkSender
    {
        public array $sent = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->sent[] = ['contact' => $contact->contact];
        }
    };
    app()->instance(AccountLinkSender::class, $this->links);

    $this->codes = new class implements OtpSender
    {
        public ?string $code = null;

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            $this->code = $code;
        }
    };
    app()->instance(OtpSender::class, $this->codes);
});

function rcPending(string $email = 'typo@example.com'): array
{
    $user = User::factory()->create(['status' => 'UNVERIFIED', 'verified_at' => null, 'activation_pending' => true]);
    $contact = Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    return [$user, $contact];
}

function rcAudit(string $code): ?Audit
{
    return Audit::query()->whereHas('action', fn ($q) => $q->where('code', $code))->latest('id')->first();
}

it('replaces a typo with a free contact, audits both sides and sends a new password reset link (R1.19)', function (): void {
    [$user, $old] = rcPending();

    $result = app(ReplaceContactAction::class)->handle($user, $old, 'Right.Address@Example.com', $this->appAdmin);

    expect($result['replaced'])->toBeTrue()
        ->and($result['link_sent'])->toBeTrue()
        ->and($old->fresh()->claiming_user_id)->toBeNull()
        ->and($user->contacts()->pluck('contact')->all())->toBe(['right.address@example.com'])
        ->and($this->links->sent[0]['contact'])->toBe('right.address@example.com')
        ->and(rcAudit('CONTACT_UNCLAIMED')->actor_id)->toBe($this->appAdmin->id)
        ->and(rcAudit('CONTACT_CLAIMED')->details['kind'])->toBe('EMAIL');
});

it('stops links sent to the old contact from working (R1.19, R1.17)', function (): void {
    [$user, $old] = rcPending();
    app(AccountLinkService::class)->send($user, $old);
    $oldToken = AccountToken::query()->firstOrFail();

    app(ReplaceContactAction::class)->handle($user, $old, 'right@example.com', $this->appAdmin);

    // The new password reset link replaced the old one, which no longer exists.
    expect(AccountToken::query()->whereKey($oldToken->id)->exists())->toBeFalse()
        ->and(AccountToken::query()->where('contact_id', $old->id)->exists())->toBeFalse()
        ->and(AccountToken::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses to replace a verified contact, which only an app admin can release (R1.19, R1.12)', function (): void {
    [$user, $contact] = rcPending();
    $contact->update(['verified_at' => now()]);

    expect(fn () => app(ReplaceContactAction::class)->handle($user, $contact, 'right@example.com', $this->appAdmin))
        ->toThrow(ValidationException::class, 'app admin');
});

it('refuses a new contact verified to another account (R1.19, R1.2)', function (): void {
    [$user, $old] = rcPending();
    $other = User::factory()->create();
    Contact::create(['contact' => 'taken@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $other->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    expect(fn () => app(ReplaceContactAction::class)->handle($user, $old, 'taken@example.com', $this->appAdmin))
        ->toThrow(ValidationException::class, 'verified to another account');

    expect($old->fresh()->claiming_user_id)->toBe($user->id);
});

it('overrides a claim older than 24 hours without a code (R1.19, R1.4)', function (): void {
    [$user, $old] = rcPending();
    $holder = User::factory()->create();
    Contact::create(['contact' => 'stale@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);

    $result = app(ReplaceContactAction::class)->handle($user, $old, 'stale@example.com', $this->appAdmin);

    expect($result['replaced'])->toBeTrue()
        ->and(Contact::byValue('stale@example.com')->first()->claiming_user_id)->toBe($user->id)
        ->and(Contact::byValue('stale@example.com')->first()->verified_at)->toBeNull()
        ->and(rcAudit('CONTACT_OVERRIDE_STALE'))->not->toBeNull();
});

it('settles a fresher claim with a code the actor sends to the new contact (R1.19, R1.4)', function (): void {
    [$user, $old] = rcPending();
    $holder = User::factory()->create();
    Contact::create(['contact' => 'fresh@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    $replace = app(ReplaceContactAction::class);

    expect($replace->conflictFor('fresh@example.com'))->toBe(ContactConflictMethod::Otp)
        ->and($replace->liveCodeExpiry('fresh@example.com'))->toBeNull();

    // No code sent automatically: submitting without one is refused and sends nothing.
    expect(fn () => $replace->handle($user, $old, 'fresh@example.com', $this->appAdmin))->toThrow(ValidationException::class, 'Send a code');
    expect($this->codes->code)->toBeNull();

    $replace->sendCode('fresh@example.com', $this->appAdmin);

    expect($this->codes->code)->not->toBeNull()
        ->and($replace->liveCodeExpiry('fresh@example.com'))->not->toBeNull()
        ->and($old->fresh()->claiming_user_id)->toBe($user->id);

    expect(fn () => $replace->handle($user, $old, 'fresh@example.com', $this->appAdmin, null, '000000'))->toThrow(ValidationException::class);

    $result = $replace->handle($user, $old, 'fresh@example.com', $this->appAdmin, null, $this->codes->code);

    // The code proved the person controls it, so the contact is verified at once, as in registration.
    expect($result['replaced'])->toBeTrue()
        ->and(Contact::byValue('fresh@example.com')->first()->claiming_user_id)->toBe($user->id)
        ->and(Contact::byValue('fresh@example.com')->first()->verified_at)->not->toBeNull()
        ->and($user->fresh()->status->value)->toBe('VERIFIED')
        ->and(rcAudit('CONTACT_OVERRIDE_OTP'))->not->toBeNull();
});

it('only sends a code where one is needed (R1.19)', function (): void {
    expect(fn () => app(ReplaceContactAction::class)->sendCode('free@example.com', $this->appAdmin))->toThrow(ValidationException::class, 'No code is needed')
        ->and(fn () => app(ReplaceContactAction::class)->sendCode('nonsense', $this->appAdmin))->toThrow(ValidationException::class, 'valid email');
});

it('describes the typed contact like the wizard does (R1.19)', function (): void {
    $holder = User::factory()->create();
    Contact::create(['contact' => 'stale@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);
    Contact::create(['contact' => 'verified@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    $replace = app(ReplaceContactAction::class);

    expect($replace->availabilityHint('free@example.com'))->toContain('Available')
        ->and($replace->availabilityHint('stale@example.com'))->toContain('older unverified claim')
        ->and($replace->availabilityHint('verified@example.com'))->toContain('Blocked')
        ->and($replace->availabilityHint('nonsense'))->toBeNull();
});
it('refuses an actor who does not reach the person, and the same contact twice (R1.19, R1.18)', function (): void {
    [$user, $old] = rcPending();
    $outsider = User::factory()->create();

    expect(fn () => app(ReplaceContactAction::class)->handle($user, $old, 'right@example.com', $outsider))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReplaceContactAction::class)->handle($user, $old, 'typo@example.com', $this->appAdmin))
        ->toThrow(ValidationException::class);

    expect(app(ContactConflictResolver::class))->not->toBeNull();
});

it('shows the replace form like the wizard contact step and replaces through it (R1.19)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user] = rcPending('typo@example.com');

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction(TestAction::make('replaceContact')->schemaComponent('contacts.contact_rows.'.$user->contacts()->whereNull('verified_at')->first()->id.'.contactActions', schema: 'infolist'))
        ->assertSuccessful();

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->callAction(TestAction::make('replaceContact')->schemaComponent('contacts.contact_rows.'.$user->contacts()->whereNull('verified_at')->first()->id.'.contactActions', schema: 'infolist'), ['contact_id' => $user->contacts()->first()->id, 'new_contact' => 'right@example.com'])
        ->assertHasNoActionErrors();

    expect($user->contacts()->pluck('contact')->all())->toBe(['right@example.com']);
});

it('replaces with a verified proof of the code instead of typing it again, and refuses a proof for another claim (R1.19)', function (): void {
    [$user, $old] = rcPending();
    $holder = User::factory()->create();
    $claim = Contact::create(['contact' => 'proof@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    $replace = app(ReplaceContactAction::class);
    $replace->sendCode('proof@example.com', $this->appAdmin);

    expect(fn () => $replace->checkCode('proof@example.com', '000000'))->toThrow(ValidationException::class);

    $proof = $replace->checkCode('proof@example.com', $this->codes->code);

    expect($replace->proofIsValid($proof, 'proof@example.com'))->toBeTrue()
        ->and($replace->proofIsValid($proof, 'other@example.com'))->toBeFalse()
        ->and($replace->proofIsValid(null, 'proof@example.com'))->toBeFalse()
        // Nothing is released by checking.
        ->and($claim->fresh()->claiming_user_id)->toBe($holder->id);

    // The claim changed hands since the proof: it no longer counts.
    $claim->update(['claiming_user_id' => User::factory()->create()->id, 'user_claimed_at' => now()->subMinutes(30)]);
    expect($replace->proofIsValid($proof, 'proof@example.com'))->toBeFalse();

    $claim->update(['claiming_user_id' => $holder->id, 'user_claimed_at' => $proof['claimed_at']]);
    $result = $replace->handle($user, $old, 'proof@example.com', $this->appAdmin, null, null, $proof);

    expect($result['replaced'])->toBeTrue()
        ->and(Contact::byValue('proof@example.com')->first()->verified_at)->not->toBeNull();
});

it('holds the form until a fresh claim code is verified, and lets the actor go back to the input (R1.19)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $old] = rcPending();
    $holder = User::factory()->create();
    Contact::create(['contact' => 'held@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    app(ReplaceContactAction::class)->sendCode('held@example.com', $this->appAdmin);

    $action = TestAction::make('replaceContact')->schemaComponent('contacts.contact_rows.'.$user->contacts()->whereNull('verified_at')->first()->id.'.contactActions', schema: 'infolist');
    $page = Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction($action)
        ->setActionData(['contact_id' => $old->id, 'new_contact' => 'held@example.com', 'code' => '000000'])
        ->call('verifyReplaceCode')
        ->assertHasErrors(['mountedActions.0.data.code']);

    expect($page->get('replaceProof'))->toBeNull();

    $page->setActionData(['contact_id' => $old->id, 'new_contact' => 'held@example.com', 'code' => $this->codes->code])
        ->call('verifyReplaceCode')
        ->assertHasNoErrors();

    expect($page->get('replaceProof'))->not->toBeNull();

    $page->callMountedAction()->assertHasNoActionErrors();

    expect($user->contacts()->pluck('contact')->all())->toBe(['held@example.com'])
        ->and($user->contacts()->first()->verified_at)->not->toBeNull();
});

it('starts the replace form filled with its defaults, so the typed contact is not lost (R1.19)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $old] = rcPending();

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction(TestAction::make('replaceContact')->schemaComponent('contacts.contact_rows.'.$user->contacts()->whereNull('verified_at')->first()->id.'.contactActions', schema: 'infolist'))
        ->assertSet('contactActionTargetId', $old->id)
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0')
        ->fillForm(['new_contact' => 'right@example.com'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($user->contacts()->pluck('contact')->all())->toBe(['right@example.com']);
});

it('keeps the submit enabled while the input is back for editing, and holds it again once the contact is held (R1.19)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $old] = rcPending();
    $holder = User::factory()->create();
    Contact::create(['contact' => 'held2@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);

    $page = Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction(TestAction::make('replaceContact')->schemaComponent('contacts.contact_rows.'.$user->contacts()->whereNull('verified_at')->first()->id.'.contactActions', schema: 'infolist'))
        ->fillForm(['new_contact' => 'held2@example.com']);

    $needs = fn (): bool => (new ReflectionMethod(AccountActions::class, 'replaceNeedsProof'))->invoke(null, $page->instance());

    expect($needs())->toBeTrue();

    $page->set('replaceEditing', true);
    expect($needs())->toBeFalse();

    // Submitting with the contact still held stops, and shows the claim section again.
    $page->callMountedAction()->assertHasActionErrors();
    expect($page->get('replaceEditing'))->toBeFalse()
        ->and($needs())->toBeTrue();
});

it('adds another contact to a verified person, only claimed until they verify it (R1.20)', function (): void {
    $user = User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]);
    Contact::create(['contact' => 'first@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $result = app(ReplaceContactAction::class)->add($user, '0912 345 6789', $this->appAdmin);

    $added = Contact::byValue('+639123456789')->first();

    expect($result['replaced'])->toBeTrue()
        ->and($user->contacts()->count())->toBe(2)
        ->and($added->kind->value)->toBe('PHONE_NUMBER')
        ->and($added->verified_at)->toBeNull()
        ->and($this->links->sent)->toBe([])
        ->and(rcAudit('CONTACT_CLAIMED')->actor_id)->toBe($this->appAdmin->id)
        ->and(rcAudit('CONTACT_UNCLAIMED'))->toBeNull();
});

it('gives a pending account with no contact left a password reset link on its new one, but not when it already has another (R1.20)', function (): void {
    [$user, $old] = rcPending();
    $old->update(['claiming_user_id' => null, 'user_claimed_at' => null]);

    app(ReplaceContactAction::class)->add($user, 'new@example.com', $this->appAdmin);

    expect($this->links->sent)->toHaveCount(1)->and($this->links->sent[0]['contact'])->toBe('new@example.com');

    app(ReplaceContactAction::class)->add($user->fresh(), 'second@example.com', $this->appAdmin);

    expect($this->links->sent)->toHaveCount(1);
});

it('refuses a contact that was revoked from this person unless an app admin adds it back (R1.20, R1.12)', function (): void {
    $facility = BsfVerified::factory()->create(['kind' => 'BLOOD_BANK', 'status' => 'ACTIVE'])->fresh();
    $staff = User::factory()->create();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $staff->id, 'bsf_verified_id' => $facility->id, 'role' => 'ADMINISTRATOR', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $staff = $staff->fresh();

    $user = User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]);
    DonorAccount::factory()->create(['user_id' => $user->id]);
    $contact = Contact::create(['contact' => 'gone@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    app(ReleaseContactAction::class)->handle($contact, 'dispute', $this->appAdmin);

    expect(RevokedContacts::wasRevokedFrom('gone@example.com', $user))->toBeTrue()
        ->and(RevokedContacts::wasRevokedFrom('other@example.com', $user))->toBeFalse()
        ->and(fn () => app(ReplaceContactAction::class)->add($user->fresh(), 'gone@example.com', $staff))->toThrow(ValidationException::class, 'Only an app admin can add it back');

    // Any other contact is fine for staff in scope.
    app(ReplaceContactAction::class)->add($user->fresh(), 'fresh-start@example.com', $staff);
    expect($user->contacts()->pluck('contact')->all())->toBe(['fresh-start@example.com']);

    // An app admin may put it back.
    app(ReplaceContactAction::class)->add($user->fresh(), 'gone@example.com', $this->appAdmin);
    expect($user->contacts()->count())->toBe(2);
});

it('lets a code-proven new contact recover a revoked person, who is verified again (R1.20)', function (): void {
    $user = User::factory()->create(['status' => 'UNVERIFIED', 'verified_at' => null]);
    $holder = User::factory()->create();
    Contact::create(['contact' => 'claimed@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    $replace = app(ReplaceContactAction::class);
    $replace->sendCode('claimed@example.com', $this->appAdmin);

    $replace->add($user, 'claimed@example.com', $this->appAdmin, null, $this->codes->code);

    expect(Contact::byValue('claimed@example.com')->first()->verified_at)->not->toBeNull()
        ->and($user->fresh()->status->value)->toBe('VERIFIED');
});

it('does not let someone add a contact for a person they cannot reach (R1.20, R1.18)', function (): void {
    $outsider = User::factory()->create();
    [$user] = rcPending();

    expect(fn () => app(ReplaceContactAction::class)->add($user, 'x@example.com', $outsider))->toThrow(AuthorizationException::class);
});

it('offers Add contact on the details page and adds through it (R1.20)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    $user = User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]);
    $action = TestAction::make('addContact')->schemaComponent('contacts', schema: 'infolist');

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->assertActionVisible($action)
        ->mountAction($action)
        ->assertSchemaComponentExists('new_contact', 'mountedActionSchema0')
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0')
        ->fillForm(['new_contact' => 'added@example.com'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($user->contacts()->pluck('contact')->all())->toBe(['added@example.com']);
});

it('counts a wrong code typed at submit against the attempt cap, not rolled back (R1.19, R1.4)', function (): void {
    [$user, $old] = rcPending();
    $holder = User::factory()->create();
    $held = Contact::create(['contact' => 'held3@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    app(ReplaceContactAction::class)->sendCode('held3@example.com', $this->appAdmin);

    expect(fn () => app(ReplaceContactAction::class)->handle($user, $old, 'held3@example.com', $this->appAdmin, null, '000000'))
        ->toThrow(ValidationException::class)
        ->and($held->fresh()->failed_attempts)->toBe(1)
        ->and($held->fresh()->claiming_user_id)->toBe($holder->id);
});

it('sends a pending person no link when the new contact is a mobile number, and says a code comes on Forgot password (R1.9, R1.19)', function (): void {
    [$user, $old] = rcPending();

    $result = app(ReplaceContactAction::class)->handle($user, $old, '0912 345 6789', $this->appAdmin);

    expect($result['replaced'])->toBeTrue()
        ->and($result['link_sent'])->toBeFalse()
        ->and($result['by_code'])->toBeTrue()
        ->and($this->links->sent)->toBeEmpty()
        ->and(AccountToken::query()->count())->toBe(0);
});
