<?php

use App\Actions\AddOwnContactAction;
use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Donor\Pages\AddContact;
use App\Jobs\DeliverNotificationContact;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
 * R1.23 (drafted, B113) — the donor panel's Add a contact page: the contact and the current password, then the code in
 * six boxes. The contact is claimed only when the code is entered.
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

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            $this->code = $code;
            $this->sentTo = $target->contact;
            $this->sent++;
        }
    };
    app()->instance(OtpSender::class, $this->codes);

    $this->user = User::factory()->create(['require_pw_change' => false, 'termsconditions_consented' => true]);
    DonorAccount::factory()->create(['user_id' => $this->user->id]);
    Contact::factory()->claimedBy($this->user->id)->create(['contact' => 'me@example.com', 'kind' => 'EMAIL']);

    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs($this->user, 'donor');
});

it('offers Add a contact on Account, and Verify only beside a contact that is not verified (R1.23)', function (): void {
    Contact::factory()->claimedBy($this->user->id)->create(['contact' => 'pending@example.com', 'kind' => 'EMAIL', 'verified_at' => null]);

    Livewire::test(AccountContacts::class)
        ->assertSee('Add a contact')
        ->assertSee('Verify pending@example.com')
        ->assertDontSee('Verify me@example.com');
});

it('adds a contact through the page: the contact and password, then the code in six boxes (R1.23)', function (): void {
    Livewire::test(AddContact::class)
        ->assertFormFieldIsHidden('code')
        ->assertSee('Send code')
        ->fillForm(['contact' => 'new@example.com', 'password' => 'password'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertFormFieldIsVisible('code')
        ->assertFormFieldIsHidden('contact')
        ->assertFormFieldIsHidden('password')
        ->assertSee('A code was sent to new@example.com if it can be added')
        ->assertSee('Digit 6 of 6')
        ->fillForm(['code' => $this->codes->code])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(AccountContacts::getUrl());

    $added = Contact::byValue('new@example.com')->firstOrFail();

    expect($this->codes->sentTo)->toBe('new@example.com')
        ->and($added->claiming_user_id)->toBe($this->user->id)
        ->and($added->verified_at)->not->toBeNull();
});

it('claims nothing before the code is entered, and a wrong code is reported on the code (R1.23)', function (): void {
    $page = Livewire::test(AddContact::class)
        ->fillForm(['contact' => 'new@example.com', 'password' => 'password'])
        ->call('submit');

    expect(Contact::byValue('new@example.com')->exists())->toBeFalse();

    $wrong = $this->codes->code === '111111' ? '222222' : '111111';

    $page->fillForm(['code' => $wrong])
        ->call('submit')
        ->assertHasErrors(['data.code'])
        ->assertFormFieldIsVisible('code');

    expect(Contact::byValue('new@example.com')->exists())->toBeFalse();
});

it('reports a wrong current password on the password and sends nothing (R1.23)', function (): void {
    Livewire::test(AddContact::class)
        ->fillForm(['contact' => 'new@example.com', 'password' => 'not-it'])
        ->call('submit')
        ->assertHasErrors(['data.password'])
        ->assertFormFieldIsVisible('password');

    expect($this->codes->sent)->toBe(0);
});

it('answers a contact held by someone else exactly as it answers a free one, and sends it nothing (R1.2, R1.23)', function (): void {
    $other = User::factory()->create();
    Contact::factory()->claimedBy($other->id)->create(['contact' => 'held@example.com', 'kind' => 'EMAIL']);

    Livewire::test(AddContact::class)
        ->fillForm(['contact' => 'held@example.com', 'password' => 'password'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSee('A code was sent to held@example.com if it can be added')
        ->assertFormFieldIsVisible('code');

    expect($this->codes->sent)->toBe(0);
});

it('goes back to the first step to send a new code, with the contact still filled in (R1.23)', function (): void {
    Livewire::test(AddContact::class)
        ->fillForm(['contact' => 'new@example.com', 'password' => 'password'])
        ->call('submit')
        ->call('startOver')
        ->assertFormFieldIsVisible('contact')
        ->assertFormSet(['contact' => 'new@example.com'])
        ->assertSee('Send code');
});

it('picks up a code already sent when the page is opened again (R1.23)', function (): void {
    app(AddOwnContactAction::class)->sendCode($this->user, 'new@example.com', 'password');

    Livewire::test(AddContact::class)
        ->assertSet('sent.display', 'new@example.com')
        ->assertFormFieldIsVisible('code');
});

it('verifies one of the donor\'s own unverified contacts, named by the link from Account (R1.22, R1.23)', function (): void {
    $pending = Contact::factory()->claimedBy($this->user->id)->create(['contact' => 'pending@example.com', 'kind' => 'EMAIL', 'verified_at' => null]);

    Livewire::withQueryParams(['contact' => $pending->getKey()])
        ->test(AddContact::class)
        ->assertSee('Verify your contact')
        ->assertFormSet(['contact' => 'pending@example.com'])
        ->fillForm(['password' => 'password'])
        ->call('submit')
        ->fillForm(['code' => $this->codes->code])
        ->call('submit')
        ->assertRedirect(AccountContacts::getUrl());

    expect($pending->fresh()->verified_at)->not->toBeNull();
});
