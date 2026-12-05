<?php

use App\Actions\VerifyContactAction;
use App\Exceptions\CodeNotSent;
use App\Filament\Pages\Auth\Login as AdminLogin;
use App\Models\AppAdminAccount;
use App\Models\Contact;
use App\Models\LoginOtpChallenge;
use App\Models\User;
use App\Services\Auth\LoginChallengeService;
use App\Services\Otp\ContactOtpService;
use App\Services\Otp\OtpSender;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| B72 / R1.3 - a code the mail server or SMS provider could not deliver is taken back, so the person is told, is not left
| waiting out a cooldown for a code that never left, and has spent none of the hourly allowance.
*/

beforeEach(function (): void {
    Cache::flush();

    $this->down = new class implements OtpSender
    {
        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            throw new RuntimeException('Connection could not be established with host 127.0.0.1:1025');
        }
    };

    $this->up = new class implements OtpSender
    {
        /** @var list<string> */
        public array $codes = [];

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            $this->codes[] = $code;
        }
    };
});

function codePerson(bool $verified = true): array
{
    $user = User::factory()->create(['password' => bcrypt('password'), 'termsconditions_consented' => true, 'require_pw_change' => false]);
    $contact = Contact::create([
        'contact' => 'person'.$user->id.'@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => $verified ? now() : null,
        'created_at' => now(),
    ]);

    return [$user, $contact];
}

it('takes back a sign-in code that could not be sent, new or re-issued, so the person can ask again at once (B72)', function (): void {
    [$user, $contact] = codePerson();

    app()->instance(OtpSender::class, $this->down);
    expect(fn () => app(LoginChallengeService::class)->issue($user, $contact, 'device-1'))->toThrow(CodeNotSent::class, CodeNotSent::MESSAGE)
        ->and(LoginOtpChallenge::count())->toBe(0);

    app()->instance(OtpSender::class, $this->up);
    app(LoginChallengeService::class)->issue($user, $contact, 'device-1');
    expect($this->up->codes)->toHaveCount(1);

    // The code has lapsed; a re-issue that cannot be sent leaves the row as it was.
    $this->travel(6)->minutes();
    $before = LoginOtpChallenge::sole()->only(['otp', 'otp_expiry', 'resend_count']);

    app()->instance(OtpSender::class, $this->down);
    expect(fn () => app(LoginChallengeService::class)->issue($user, $contact, 'device-1'))->toThrow(CodeNotSent::class);
    expect(LoginOtpChallenge::sole()->only(['otp', 'otp_expiry', 'resend_count']))->toEqual($before);

    app()->instance(OtpSender::class, $this->up);
    app(LoginChallengeService::class)->issue($user, $contact, 'device-1');
    expect($this->up->codes)->toHaveCount(2);
});

it('tells the person on the sign-in form, and on Resend code, that the code could not be sent (B72)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    [$user] = codePerson();
    AppAdminAccount::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'suspended' => false, 'created_by' => null, 'updated_by' => null, 'created_at' => now(), 'updated_at' => now()]);
    $email = $user->emailContact->contact;

    app()->instance(OtpSender::class, $this->down);
    Livewire::test(AdminLogin::class)
        ->set('data.email', $email)
        ->set('data.password', 'password')
        ->call('authenticate')
        ->assertHasErrors(['data.email' => CodeNotSent::MESSAGE]);
    expect(LoginOtpChallenge::count())->toBe(0);

    app()->instance(OtpSender::class, $this->up);
    $page = Livewire::test(AdminLogin::class)
        ->set('data.email', $email)
        ->set('data.password', 'password')
        ->call('authenticate');
    expect(LoginOtpChallenge::count())->toBe(1);

    $this->travel(6)->minutes();
    app()->instance(OtpSender::class, $this->down);
    $page->call('resendOtp')->assertNotified('Code not sent');

    app()->instance(OtpSender::class, $this->up);
    $page->call('resendOtp')->assertNotified('A new code was sent');
});

it('releases the hourly slot and the stored code when a contact code cannot be sent, for the person and for staff (B72, R1.3)', function (?int $staffId): void {
    [, $contact] = codePerson(verified: false);
    $otp = app(ContactOtpService::class);

    // More failures than either allowance (5 shared, 3 per staff member) would let through if each spent a slot.
    foreach (range(1, 6) as $attempt) {
        expect(fn () => $otp->issueAndSend($contact, $this->down, $staffId))->toThrow(CodeNotSent::class);
    }

    expect($contact->fresh()->claim_otp)->toBeNull()
        ->and($contact->fresh()->claim_otp_expiry)->toBeNull();

    $otp->issueAndSend($contact, $this->up, $staffId);

    expect($this->up->codes)->toHaveCount(1);
})->with(['the person' => [null], 'a staff member' => [7]]);

it('reports an unsent code to staff verifying a contact (B72, R1.22)', function (): void {
    [$user, $contact] = codePerson(verified: false);
    app()->instance(OtpSender::class, $this->down);

    expect(fn () => app(VerifyContactAction::class)->sendCode($user, $contact, User::factory()->withAppAdmin()->create()))
        ->toThrow(CodeNotSent::class, CodeNotSent::MESSAGE);
});
