<?php

use App\Actions\AddFacilityContactAction;
use App\Actions\RemoveFacilityContactAction;
use App\Exceptions\CodeNotSent;
use App\Filament\Facility\Pages\AddFacilityContact;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Models\Audit;
use App\Models\BsfContact;
use App\Models\Contact;
use App\Services\Otp\OtpSender;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.7 — a facility administrator adds a contact the facility shows to the public, proven
 * with a code before it is recorded, and removes one at once.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->admin = T::user(T::profile('Admin', 'Bank'));
    T::staff($this->admin, $this->bank, 'ADMINISTRATOR');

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

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->admin, 'facility');
    Filament::setTenant($this->bank);
});

it('records a contact only after the code sent to it is entered (R3.7)', function (): void {
    $action = app(AddFacilityContactAction::class);

    $pending = $action->sendCode($this->bank, '0917 123 4567', $this->admin);

    expect($this->codes->sentTo)->toBe('+639171234567')
        ->and(BsfContact::count())->toBe(0);

    $contact = $action->handle($this->bank, $pending, $this->codes->code, $this->admin);
    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'FACILITY_CONTACT_ADDED'))->firstOrFail();

    expect($contact->contact)->toBe('+639171234567')
        ->and($contact->bsf_verified_id)->toBe($this->bank->id)
        ->and($contact->verified_at)->not->toBeNull()
        ->and($pending)->toBeNull()
        ->and($audit->subject_id)->toBe($this->bank->bsf_id)
        ->and($audit->actor_id)->toBe($this->admin->id)
        ->and($audit->details['contact'])->toBe('+639171234567');
});

it('records nothing on a wrong code, and spends the code after five wrong attempts (R3.7)', function (): void {
    $action = app(AddFacilityContactAction::class);
    $pending = $action->sendCode($this->bank, 'bank@example.org', $this->admin);

    foreach (range(1, 4) as $attempt) {
        expect(function () use ($action, &$pending): void {
            $action->handle($this->bank, $pending, '000000', $this->admin);
        })
            ->toThrow(ValidationException::class, 'incorrect');
    }

    expect($pending['attempts'])->toBe(4);

    expect(function () use ($action, &$pending): void {
        $action->handle($this->bank, $pending, '000000', $this->admin);
    })
        ->toThrow(ValidationException::class, 'Too many');

    // The code is spent but the contact stays, so a new code can be sent for it.
    expect(Carbon::parse($pending['expires_at'])->isPast())->toBeTrue()
        ->and($pending['value'])->toBe('bank@example.org')
        ->and(BsfContact::count())->toBe(0);

    $pending = $action->sendCode($this->bank, 'bank@example.org', $this->admin, $pending);
    $action->handle($this->bank, $pending, $this->codes->code, $this->admin);

    expect(BsfContact::count())->toBe(1);
});

it('refuses an expired code (R3.7)', function (): void {
    $action = app(AddFacilityContactAction::class);
    $pending = $action->sendCode($this->bank, 'bank@example.org', $this->admin);

    $this->travel(6)->minutes();

    expect(fn () => $action->handle($this->bank, $pending, $this->codes->code, $this->admin))
        ->toThrow(ValidationException::class, 'expired')
        ->and(BsfContact::count())->toBe(0);
});

it('sends no second code while one is live, and caps codes per contact and per staff member (R3.7)', function (): void {
    $action = app(AddFacilityContactAction::class);
    $pending = $action->sendCode($this->bank, 'bank@example.org', $this->admin);

    expect(fn () => $action->sendCode($this->bank, 'bank@example.org', $this->admin, $pending))
        ->toThrow(ValidationException::class, 'already sent');

    // Each expiry allows one more, up to the staff member's own cap of three.
    foreach (range(1, 2) as $_) {
        $this->travel(6)->minutes();
        $pending = $action->sendCode($this->bank, 'bank@example.org', $this->admin, $pending);
    }

    $this->travel(6)->minutes();

    expect(fn () => $action->sendCode($this->bank, 'bank@example.org', $this->admin, $pending))
        ->toThrow(ValidationException::class, 'too many codes')
        ->and($this->codes->sent)->toBe(3);
});

it('refuses a contact a facility already lists, whichever facility it is (R3.7)', function (): void {
    $other = T::facility('Other Bank');
    BsfContact::factory()->for($other, 'facility')->create(['contact' => 'taken@example.org']);

    expect(fn () => app(AddFacilityContactAction::class)->sendCode($this->bank, 'Taken@Example.org', $this->admin))
        ->toThrow(ValidationException::class, 'already listed')
        ->and($this->codes->sent)->toBe(0);
});

it('does not refuse a contact a user or donor holds (R3.7)', function (): void {
    Contact::create(['contact' => 'user@example.org', 'kind' => 'EMAIL', 'claiming_user_id' => $this->admin->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $action = app(AddFacilityContactAction::class);
    $pending = $action->sendCode($this->bank, 'user@example.org', $this->admin);
    $action->handle($this->bank, $pending, $this->codes->code, $this->admin);

    expect(BsfContact::where('contact', 'user@example.org')->exists())->toBeTrue();
});

it('rejects something that is neither an email nor a Philippine mobile number (R3.7)', function (): void {
    expect(fn () => app(AddFacilityContactAction::class)->sendCode($this->bank, 'not a contact', $this->admin))
        ->toThrow(ValidationException::class, 'valid email');
});

it('lets only the facility\'s own administrators add or remove (R3.7)', function (): void {
    $staffUser = T::user(T::profile('Plain', 'Staff'));
    T::staff($staffUser, $this->bank, 'STAFF');

    $otherBank = T::facility('Other Bank');
    $otherAdmin = T::user(T::profile('Other', 'Admin'));
    T::staff($otherAdmin, $otherBank, 'ADMINISTRATOR');

    $contact = BsfContact::factory()->for($this->bank, 'facility')->create();

    foreach ([$staffUser, $otherAdmin] as $actor) {
        expect(fn () => app(AddFacilityContactAction::class)->sendCode($this->bank, 'x@example.org', $actor))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(RemoveFacilityContactAction::class)->handle($contact, $actor))
            ->toThrow(AuthorizationException::class);
    }

    expect($contact->fresh())->not->toBeNull();
});

it('removes a contact at once, including the last, and frees it for another facility (R3.7)', function (): void {
    $contact = BsfContact::factory()->for($this->bank, 'facility')->create(['contact' => 'last@example.org']);

    app(RemoveFacilityContactAction::class)->handle($contact, $this->admin);

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'FACILITY_CONTACT_REMOVED'))->firstOrFail();

    expect(BsfContact::count())->toBe(0)
        ->and($audit->details['contact'])->toBe('last@example.org')
        ->and($audit->details['by'])->toBe('facility_administrator')
        ->and($audit->subject_id)->toBe($this->bank->bsf_id);

    $other = T::facility('Other Bank');
    expect(BsfContact::factory()->for($other, 'facility')->create(['contact' => 'last@example.org'])->exists)->toBeTrue();
});

it('adds a contact through the page: send, then enter the code (R3.7)', function (): void {
    $page = Livewire::test(AddFacilityContact::class)
        ->fillForm(['contact' => 'page@example.org'])
        ->assertFormFieldIsHidden('code')
        ->assertSee('Send code')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertFormFieldIsVisible('code')
        ->assertFormFieldIsHidden('contact')
        ->assertSee('Contact: page@example.org')
        ->assertSee('You can send a new one in')
        ->assertSee('Verify and add')
        ->assertSee('Use another contact');

    expect(BsfContact::count())->toBe(0);

    $page
        ->fillForm(['code' => '000000'])
        ->call('submit')
        ->assertHasFormErrors(['code']);

    $page
        ->fillForm(['code' => $this->codes->code])
        ->call('submit')
        ->assertRedirect(EditFacilityProfile::getUrl());

    expect(BsfContact::where('contact', 'page@example.org')->exists())->toBeTrue();
});

it('resends a code to the same contact from the page only once the live one has expired (R3.7)', function (): void {
    $page = Livewire::test(AddFacilityContact::class)
        ->fillForm(['contact' => 'page@example.org'])
        ->call('submit');

    $page->call('resendCode')->assertHasErrors(['data.contact']);

    expect($this->codes->sent)->toBe(1);

    $this->travel(6)->minutes();

    $page->call('resendCode')->assertHasNoErrors();

    expect($this->codes->sent)->toBe(2)
        ->and($this->codes->sentTo)->toBe('page@example.org');
});

it('shows the public-display note on the add page and the profile (R3.7)', function (): void {
    Livewire::test(AddFacilityContact::class)->assertSee('shown to the public');

    Livewire::test(EditFacilityProfile::class)
        ->assertSee('Public contacts')
        ->assertSee('shown to the public');
});

it('lists the contacts on the profile, and removing one there takes effect at once (R3.7)', function (): void {
    $contact = BsfContact::factory()->for($this->bank, 'facility')->create(['contact' => 'shown@example.org']);

    Livewire::test(EditFacilityProfile::class)
        ->assertSee('shown@example.org')
        ->callAction(TestAction::make('removeContact'.$contact->id)->schemaComponent('contactRow'.$contact->id))
        ->assertNotified('Contact removed');

    expect(BsfContact::count())->toBe(0);
});

it('offers no add or remove controls to staff who are not administrators (R3.7)', function (): void {
    $staffUser = T::user(T::profile('Plain', 'Staff'));
    T::staff($staffUser, $this->bank, 'STAFF');
    $this->actingAs($staffUser, 'facility');

    expect(AddFacilityContact::canAccess())->toBeFalse();
});

it('tells the administrator a code could not be sent, and spends none of the hourly allowance (R3.7, B72)', function (): void {
    $codesDown = new class implements OtpSender
    {
        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            throw new RuntimeException('Connection could not be established with host 127.0.0.1:1025');
        }
    };
    $working = app(OtpSender::class);

    // More failures than the per-staff allowance (3) would let through if each spent a slot.
    app()->instance(OtpSender::class, $codesDown);
    foreach (range(1, 4) as $attempt) {
        expect(fn () => app(AddFacilityContactAction::class)->sendCode($this->bank, 'bank@example.org', $this->admin))
            ->toThrow(CodeNotSent::class, CodeNotSent::MESSAGE);
    }

    app()->instance(OtpSender::class, $working);

    expect(app(AddFacilityContactAction::class)->sendCode($this->bank, 'bank@example.org', $this->admin))->not->toBeNull();
});
