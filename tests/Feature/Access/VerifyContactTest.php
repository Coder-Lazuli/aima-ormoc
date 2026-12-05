<?php

use App\Actions\VerifyContactAction;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\User;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * R1.22: staff verify a person's own unverified contact with a code the person reads out.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->appAdmin = User::factory()->withAppAdmin()->create();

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

function vcPerson(string $email = 'mine@example.com'): array
{
    $user = User::factory()->create(['status' => 'UNVERIFIED', 'verified_at' => null]);
    $contact = Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    return [$user, $contact];
}

it('verifies the contact and the person with the code sent to it, audited with the staff member (R1.22, R1.21)', function (): void {
    [$user, $contact] = vcPerson();
    $verify = app(VerifyContactAction::class);

    $verify->sendCode($user, $contact, $this->appAdmin);
    $verify->handle($user, $contact->fresh(), $this->appAdmin, null, $this->codes->code);

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_VERIFIED'))->firstOrFail();

    expect($contact->fresh()->verified_at)->not->toBeNull()
        ->and($user->fresh()->status->value)->toBe('VERIFIED')
        ->and($audit->actor_id)->toBe($this->appAdmin->id)
        ->and($audit->details['by_staff'])->toBeTrue();
});

it('does not verify on a wrong code, and an expired one is refused (R1.22)', function (): void {
    [$user, $contact] = vcPerson();
    $verify = app(VerifyContactAction::class);
    $verify->sendCode($user, $contact, $this->appAdmin);

    expect(fn () => $verify->handle($user, $contact->fresh(), $this->appAdmin, null, '000000'))->toThrow(ValidationException::class, 'incorrect')
        ->and($contact->fresh()->verified_at)->toBeNull()
        ->and($contact->fresh()->failed_attempts)->toBe(1);

    $this->travel(10)->minutes();

    expect(fn () => $verify->handle($user, $contact->fresh(), $this->appAdmin, null, $this->codes->code))->toThrow(ValidationException::class, 'expired')
        ->and($contact->fresh()->verified_at)->toBeNull();
});

it('refuses to verify with neither a code nor a proof (R1.22)', function (): void {
    [$user, $contact] = vcPerson();

    expect(fn () => app(VerifyContactAction::class)->handle($user, $contact, $this->appAdmin))->toThrow(ValidationException::class, 'Send a code')
        ->and($contact->fresh()->verified_at)->toBeNull();
});

it('submits on a verified proof, refused for another contact, a changed claim, or after 15 minutes (R1.22)', function (): void {
    [$user, $contact] = vcPerson();
    $other = Contact::create(['contact' => 'second@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    $verify = app(VerifyContactAction::class);

    $verify->sendCode($user, $contact, $this->appAdmin);
    $proof = $verify->checkCode($user, $contact->fresh(), $this->codes->code, $this->appAdmin);

    expect($verify->proofIsValid($proof, $contact->fresh()))->toBeTrue()
        ->and($verify->proofIsValid($proof, $other))->toBeFalse();

    $contact->update(['user_claimed_at' => now()->addMinute()]);
    expect($verify->proofIsValid($proof, $contact->fresh()))->toBeFalse();

    $contact->update(['user_claimed_at' => $proof['claimed_at']]);
    $verify->handle($user, $contact->fresh(), $this->appAdmin, null, null, $proof);
    expect($contact->fresh()->verified_at)->not->toBeNull();

    [$late, $lateContact] = vcPerson('late@example.com');
    $verify->sendCode($late, $lateContact, $this->appAdmin);
    $lateProof = $verify->checkCode($late, $lateContact->fresh(), $this->codes->code, $this->appAdmin);
    $this->travel(16)->minutes();

    expect($verify->proofIsValid($lateProof, $lateContact->fresh()))->toBeFalse();
});

it('refuses a verified contact and one the person does not hold (R1.22)', function (): void {
    [$user, $contact] = vcPerson();
    [, $theirs] = vcPerson('theirs@example.com');
    $verify = app(VerifyContactAction::class);

    expect(fn () => $verify->sendCode($user, $theirs, $this->appAdmin))->toThrow(ValidationException::class, 'does not belong');

    $contact->update(['verified_at' => now()]);

    expect(fn () => $verify->sendCode($user, $contact->fresh(), $this->appAdmin))->toThrow(ValidationException::class, 'already verified');
});

it('refuses an actor who does not reach the person (R1.22, R1.18)', function (): void {
    [$user, $contact] = vcPerson();
    $outsider = User::factory()->create();

    expect(fn () => app(VerifyContactAction::class)->sendCode($user, $contact, $outsider))->toThrow(AuthorizationException::class)
        ->and(fn () => app(VerifyContactAction::class)->handle($user, $contact, $outsider, null, '123456'))->toThrow(AuthorizationException::class);
});

it('offers Verify only while a contact is unverified, and holds the submit until the code is verified (R1.22)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $contact] = vcPerson();
    $action = TestAction::make('verifyContact')->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    $page = Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->assertActionVisible($action)
        ->mountAction($action)
        ->call('sendVerifyCode')
        ->setActionData(['contact_id' => $contact->id, 'code' => '000000'])
        ->call('checkVerifyCode')
        ->assertHasErrors(['mountedActions.0.data.code']);

    expect($page->get('verifyProof'))->toBeNull();

    $page->setActionData(['contact_id' => $contact->id, 'code' => $this->codes->code])
        ->call('checkVerifyCode')
        ->assertHasNoErrors();

    expect($page->get('verifyProof'))->not->toBeNull();

    $page->callMountedAction()->assertHasNoActionErrors();

    expect($contact->fresh()->verified_at)->not->toBeNull();
});

it('disables Verify and Replace unverified with a reason once no contact is unverified, and Revoke when there is none (R1.22, R1.12, B92)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $contact] = vcPerson();
    $on = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->assertActionEnabled($on('verifyContact'))
        ->assertActionEnabled($on('replaceContact'))
        ->assertActionEnabled($on('revokeContact'));

    $contact->update(['verified_at' => now()]);

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->assertActionDisabledWithReason($on('verifyContact'))
        ->assertActionDisabledWithReason($on('replaceContact'))
        ->assertActionEnabled($on('revokeContact'));

    $contact->forceFill(['claiming_user_id' => null])->save();

    Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->assertDontSee('Actions for '.$contact->contact);
});

it('locks verification to the clicked row and resets proof when another row is opened', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $first] = vcPerson();
    $second = Contact::factory()->claimedBy($user->id)->create(['verified_at' => null]);
    $action = fn (Contact $contact): TestAction => TestAction::make('verifyContact')
        ->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    $page = Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction($action($second))
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0')
        ->setActionData(['contact_id' => $first->id])
        ->call('sendVerifyCode');

    expect($second->fresh()->claim_otp)->not->toBeNull();
    expect($first->fresh()->claim_otp)->toBeNull();
    expect($page->instance()->verifyTarget()->id)->toBe($second->id);

    $page->setActionData(['code' => $this->codes->code])->call('checkVerifyCode');
    expect($page->get('verifyProof'))->not->toBeNull();

    $page->unmountAction()->mountAction($action($first));
    expect($page->get('verifyProof'))->toBeNull();
    expect($page->instance()->verifyTarget()->id)->toBe($first->id);
});

it('reuses a live code and sends a separate code when another row is opened', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $first] = vcPerson();
    $second = Contact::factory()->claimedBy($user->id)->create(['verified_at' => null]);
    $action = fn (Contact $contact): TestAction => TestAction::make('verifyContact')
        ->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    $page = Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction($action($first))->call('sendVerifyCode');
    $sentCode = $this->codes->code;
    $hash = $first->fresh()->claim_otp;

    $page->set('verifyStep', 1)->call('sendVerifyCode');
    expect($first->fresh()->claim_otp)->toBe($hash);
    expect($this->codes->code)->toBe($sentCode);

    $page->unmountAction()->mountAction($action($second))->call('sendVerifyCode');
    expect($second->fresh()->claim_otp)->not->toBeNull();
    expect($page->instance()->verifyTarget()->id)->toBe($second->id);
});

it('does not switch to another contact when the selected row is no longer owned', function (): void {
    $this->actingAs($this->appAdmin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    [$user, $first] = vcPerson();
    $second = Contact::factory()->claimedBy($user->id)->create(['verified_at' => null]);
    $page = Livewire\Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction(TestAction::make('verifyContact')->schemaComponent('contacts.contact_rows.'.$second->id.'.contactActions', schema: 'infolist'));

    $second->update(['claiming_user_id' => User::factory()->create()->id]);

    expect($page->instance()->verifyTarget())->toBeNull();
    $page->call('sendVerifyCode')->assertNotFound();
    expect($first->fresh()->claim_otp)->toBeNull();
    expect($second->fresh()->claim_otp)->toBeNull();
});
